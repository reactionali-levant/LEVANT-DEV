<?php

declare(strict_types=1);

namespace App\Modules\StarlinkHelper\Mailbox\Native;

use App\Modules\StarlinkHelper\Mailbox\Contracts\MailboxReaderContract;
use App\Modules\StarlinkHelper\Mailbox\MailboxMessageHeader;
use RuntimeException;

/**
 * MailboxReaderContract implementation that uses PHP's native
 * ext-imap functions (`imap_open`, `imap_fetch_overview`,
 * `imap_fetchstructure`, `imap_fetchbody`, `imap_close`).
 *
 * Direct port of the previous `Support/ImapConnection` class —
 * same RAII discipline (close-on-destruct, error-stack drain on
 * close, never-throw on auth/network failure), same connection
 * string format, same timeouts. The only behavioural addition is
 * that fetchRecent() now decodes the MIME subject inline via
 * `imap_utf8()` and returns typed MailboxMessageHeader objects;
 * consumer services no longer need to know about the
 * `\stdClass`-shaped overview rows ext-imap exposes.
 *
 * This file is the ONLY code in the codebase that may call
 * `imap_*` functions directly. A future Webklex-backed
 * implementation will sit alongside this class as a sibling
 * implementation of the same contract. Until that lands,
 * `ext-imap` is required at runtime — see composer.json.
 */
final class NativeImapMailboxReader implements MailboxReaderContract
{
    /** @var \IMAP\Connection|resource|false */
    private $handle = false;

    private string $lastError = '';

    public function __construct(
        private readonly string $host,
        private readonly int $port,
        private readonly string $encryption,
        private readonly string $mailbox,
        private readonly int $openTimeout = 5,
        private readonly int $readTimeout = 5,
    ) {
        if (!function_exists('imap_open')) {
            throw new RuntimeException('PHP IMAP extension is not installed.');
        }
    }

    public function open(string $username, string $password): bool
    {
        imap_timeout(IMAP_OPENTIMEOUT, $this->openTimeout);
        imap_timeout(IMAP_READTIMEOUT, $this->readTimeout);

        $mailboxString = sprintf(
            '{%s:%d/imap/%s}%s',
            $this->host,
            $this->port,
            $this->encryption,
            $this->mailbox,
        );

        $handle = @imap_open($mailboxString, $username, $password, 0, 1);

        if ($handle === false) {
            $errors = imap_errors() ?: [];
            $alerts = imap_alerts() ?: [];
            $this->lastError = trim(implode('; ', array_merge($errors, $alerts))) ?: 'Unknown IMAP error';

            return false;
        }

        // Drain pre-existing alert buffer so it does not leak into a later call.
        imap_alerts();

        $this->handle = $handle;

        return true;
    }

    public function numMessages(): int
    {
        return $this->handle ? (int) imap_num_msg($this->handle) : 0;
    }

    public function fetchRecent(int $limit): array
    {
        if (!$this->handle || $limit < 1) {
            return [];
        }

        $total = $this->numMessages();
        if ($total === 0) {
            return [];
        }

        $start = max(1, $total - ($limit - 1));
        $end   = $total;

        $overview = imap_fetch_overview($this->handle, "$start:$end", 0);
        if (!is_array($overview)) {
            return [];
        }

        $headers = [];
        foreach ($overview as $row) {
            $headers[] = new MailboxMessageHeader(
                msgNum:  (int) ($row->msgno ?? 0),
                // imap_utf8 absorbs MIME-encoded subjects (=?UTF-8?B?…?=
                // / =?ISO-8859-1?Q?…?=) so the contract caller receives
                // a clean UTF-8 string and never needs to know about
                // the wire encoding.
                subject: isset($row->subject) ? (string) imap_utf8((string) $row->subject) : '',
                from:    isset($row->from) ? (string) $row->from : '',
                udate:   isset($row->udate) ? (int) $row->udate : null,
            );
        }

        // Newest-first per the contract — imap_fetch_overview returns
        // the requested range in ascending order.
        return array_reverse($headers);
    }

    /**
     * Best-effort extraction of a readable body from a multi-part
     * message. For non-multipart messages we read part 1; for
     * multipart we read the LAST part, which is typically the
     * HTML/text alternative.
     */
    public function fetchSmartBody(int $msgNum): string
    {
        if (!$this->handle) {
            return '';
        }

        $structure = @imap_fetchstructure($this->handle, $msgNum);
        if (!$structure) {
            return '';
        }

        if (empty($structure->parts)) {
            return $this->decodePart($msgNum, '1', (int) ($structure->encoding ?? 0));
        }

        $parts = $structure->parts;
        $lastIndex = count($parts) - 1;
        $partStruct = $parts[$lastIndex];
        $partNum = (string) ($lastIndex + 1);

        return $this->decodePart($msgNum, $partNum, (int) ($partStruct->encoding ?? 0));
    }

    /**
     * The whole message, headers included, exactly as it sits on the
     * server — the caller does its own MIME walk.
     *
     * FT_PEEK on the body fetch: without it ext-imap sets \Seen as a side
     * effect of reading. That is how the reset emails ended up marked read
     * in the owner's mailbox by a feature that then reported no email had
     * arrived. Reading is not consuming, and a tool that reads somebody's
     * mailbox should leave it as it found it.
     */
    public function fetchRawMessage(int $msgNum): string
    {
        if (!$this->handle) {
            return '';
        }

        $headers = @imap_fetchheader($this->handle, $msgNum);
        $body    = @imap_body($this->handle, $msgNum, FT_PEEK);

        if ($headers === false && $body === false) {
            $this->lastError = 'Unable to fetch raw message';

            return '';
        }

        // imap_fetchheader ends with the blank line that closes the header
        // block. Normalise it to exactly one separator so the parser sees the
        // same shape whatever the server appended.
        $headers = rtrim(is_string($headers) ? $headers : '', "\r\n");

        return $headers."\r\n\r\n".(is_string($body) ? $body : '');
    }

    public function lastError(): string
    {
        return $this->lastError;
    }

    public function close(): void
    {
        if ($this->handle) {
            @imap_close($this->handle);
            $this->handle = false;
        }

        // Drain any leftover messages from the global imap error stack
        // so they don't leak into the next request (PHP-FPM persists
        // these between requests inside the same worker).
        imap_errors();
        imap_alerts();
    }

    public function __destruct()
    {
        $this->close();
    }

    /**
     * One MIME part, decoded.
     *
     * FT_PEEK for the same reason `fetchRawMessage()` carries it: without it
     * ext-imap sets \Seen as a side effect of reading. This is the path
     * `fetchSmartBody()` takes, so the code scanner was marking every message
     * it looked at as read — including the ones it rejected — in a mailbox the
     * operator also opens by hand. It was missed when the raw path was fixed
     * because a six-digit code is found whether or not the flag moves; nothing
     * about the FEATURE looks wrong, only the mailbox.
     */
    private function decodePart(int $msgNum, string $partNum, int $encoding): string
    {
        $data = @imap_fetchbody($this->handle, $msgNum, $partNum, FT_PEEK);
        if ($data === false || $data === null) {
            return '';
        }

        return match ($encoding) {
            3       => (string) base64_decode((string) $data, true),
            4       => quoted_printable_decode((string) $data),
            default => (string) $data,
        };
    }
}
