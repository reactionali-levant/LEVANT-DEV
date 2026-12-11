<?php

declare(strict_types=1);

namespace Tests\Support\Mailbox;

use App\Modules\StarlinkHelper\Mailbox\Contracts\MailboxReaderContract;
use App\Modules\StarlinkHelper\Mailbox\MailboxMessageHeader;

/**
 * An in-memory mailbox, so the reset flow can be tested against whole raw
 * messages without an IMAP server — and on a host with no `ext-imap` at all,
 * which is how this repository's test environment runs.
 *
 * It records which methods were called. The reset path must read a message
 * through `fetchRawMessage()` and must never mark anything consumed, and a
 * recording fake is how that stays true.
 *
 * `fetchSmartBody()` reproduces the real reader's positional behaviour rather
 * than returning the whole message, so a consumer that reaches for the wrong
 * reader gets what the wrong reader actually returns. A convenient fake makes
 * every test that distinguishes the two unfalsifiable.
 */
final class FakeMailboxReader implements MailboxReaderContract
{
    /** @var list<array{subject:string, from:string, udate:?int, raw:string}> */
    private array $messages;

    private bool $open = false;

    /** @var list<string> */
    public array $calls = [];

    /** @var list<int> */
    public array $rawFetched = [];

    /**
     * @param  list<array{subject?:string, from?:string, udate?:?int, raw?:string}>  $messages
     *         oldest first, the way a mailbox is ordered
     */
    public function __construct(
        array $messages = [],
        private readonly bool $authSucceeds = true,
        private readonly string $error = '',
    ) {
        $this->messages = array_values(array_map(static fn (array $m): array => [
            'subject' => (string) ($m['subject'] ?? ''),
            'from'    => (string) ($m['from'] ?? ''),
            'udate'   => array_key_exists('udate', $m) ? $m['udate'] : null,
            'raw'     => (string) ($m['raw'] ?? ''),
        ], $messages));
    }

    public function open(string $username, string $password): bool
    {
        $this->calls[] = 'open';
        $this->open    = $this->authSucceeds;

        return $this->authSucceeds;
    }

    public function numMessages(): int
    {
        return $this->open ? count($this->messages) : 0;
    }

    public function fetchRecent(int $limit): array
    {
        $this->calls[] = 'fetchRecent';
        if (!$this->open || $limit < 1) {
            return [];
        }

        $slice   = array_slice($this->messages, max(0, count($this->messages) - $limit));
        $offset  = max(0, count($this->messages) - $limit);
        $headers = [];

        foreach ($slice as $index => $message) {
            $headers[] = new MailboxMessageHeader(
                msgNum:  $offset + $index + 1,
                subject: $message['subject'],
                from:    $message['from'],
                udate:   $message['udate'],
            );
        }

        // Newest first, per the contract.
        return array_reverse($headers);
    }

    /**
     * The positional read, modelled faithfully -- including its defect.
     *
     * This used to return the whole raw message, which made the fake a nicer
     * reader than the real one and quietly disarmed every test that was
     * supposed to tell the two apart: swapping a consumer from
     * `fetchRawMessage()` to `fetchSmartBody()` changed nothing a test could
     * see, so a regression written to catch exactly that substitution passed
     * under it.
     *
     * `NativeImapMailboxReader::fetchSmartBody()` takes the LAST top-level
     * MIME part and decodes it. For
     * `multipart/related[ multipart/alternative[...], image/png ]` that is the
     * PNG. Reproducing it here is what lets a test assert that a consumer is
     * NOT using this method, by showing what it would get if it did.
     */
    public function fetchSmartBody(int $msgNum): string
    {
        $this->calls[] = 'fetchSmartBody';

        $raw = $this->messages[$msgNum - 1]['raw'] ?? '';
        if ($raw === '') {
            return '';
        }

        [$headerBlock, $body] = self::splitOnBlankLine($raw);

        // A fixture with no header block at all is a bare body. The real
        // reader never sees one, but plenty of tests write one, and reading it
        // as a header block would return nothing at all.
        if ($body === '') {
            return $raw;
        }

        $boundary = self::boundaryOf($headerBlock);
        if ($boundary === null) {
            return $body;
        }

        $chunks = self::splitOnBoundary($body, $boundary);
        if ($chunks === []) {
            return $body;
        }

        // The defect, in one line: the LAST part, chosen by position.
        [$partHeaders, $partBody] = self::splitOnBlankLine((string) end($chunks));

        return self::decodeTransfer($partBody, $partHeaders);
    }

    /** @return array{0:string, 1:string} */
    private static function splitOnBlankLine(string $raw): array
    {
        $crlf = strpos($raw, "\r\n\r\n");
        $lf = strpos($raw, "\n\n");

        if ($crlf === false && $lf === false) {
            return [$raw, ''];
        }
        if ($crlf === false || ($lf !== false && $lf < $crlf)) {
            return [substr($raw, 0, (int) $lf), substr($raw, (int) $lf + 2)];
        }

        return [substr($raw, 0, $crlf), substr($raw, $crlf + 4)];
    }

    private static function boundaryOf(string $headerBlock): ?string
    {
        if (preg_match('/content-type:\s*multipart\/[^;]+;[^\r\n]*boundary="?([^"\r\n;]+)"?/i', $headerBlock, $m) !== 1) {
            return null;
        }

        return trim($m[1]);
    }

    /** @return list<string> */
    private static function splitOnBoundary(string $body, string $boundary): array
    {
        $delimiter = '--'.$boundary;
        $parts = [];
        $buffer = null;

        foreach (preg_split('/\r\n|\n|\r/', $body) ?: [] as $line) {
            $marker = rtrim($line, " \t");

            if ($marker === $delimiter) {
                if ($buffer !== null) {
                    $parts[] = implode("\r\n", $buffer);
                }
                $buffer = [];

                continue;
            }

            if ($marker === $delimiter.'--') {
                if ($buffer !== null) {
                    $parts[] = implode("\r\n", $buffer);
                    $buffer = null;
                }

                break;
            }

            if ($buffer !== null) {
                $buffer[] = $line;
            }
        }

        if ($buffer !== null) {
            $parts[] = implode("\r\n", $buffer);
        }

        return $parts;
    }

    private static function decodeTransfer(string $body, string $partHeaders): string
    {
        if (preg_match('/content-transfer-encoding:\s*([^\r\n]+)/i', $partHeaders, $m) !== 1) {
            return $body;
        }

        return match (strtolower(trim($m[1]))) {
            'base64' => (string) base64_decode((string) preg_replace('/\s+/', '', $body), false),
            'quoted-printable' => quoted_printable_decode($body),
            default => $body,
        };
    }

    public function fetchRawMessage(int $msgNum): string
    {
        $this->calls[]      = 'fetchRawMessage';
        $this->rawFetched[] = $msgNum;

        return $this->messages[$msgNum - 1]['raw'] ?? '';
    }

    public function lastError(): string
    {
        return $this->error;
    }

    public function close(): void
    {
        $this->calls[] = 'close';
        $this->open    = false;
    }
}
