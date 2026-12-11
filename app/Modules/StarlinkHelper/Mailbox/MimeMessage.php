<?php

declare(strict_types=1);

namespace App\Modules\StarlinkHelper\Mailbox;

/**
 * A raw RFC-822 / MIME message, reduced to the two things a body extractor
 * needs: the readable HTML part and the readable plain-text part.
 *
 * ## The defect this exists to close
 *
 * `NativeImapMailboxReader::fetchSmartBody()` picks the LAST top-level part of
 * a message and calls it the body. For a `multipart/alternative` carrying
 * plain + html that lands on the HTML by luck. For the shape a branded
 * transactional email actually has —
 *
 *     multipart/related
 *       ├── multipart/alternative
 *       │     ├── text/plain
 *       │     └── text/html      ← the body
 *       └── image/png            ← the last top-level part
 *
 * — it lands on the logo, decodes a PNG, and searches binary for a URL. It
 * never finds one, and it marked the message read on the way past. That is
 * exactly what the mailbox showed during the password-reset outage: the mail
 * was read by us, and we reported that no reset email had arrived.
 *
 * So the tree is walked rather than indexed, and a part is chosen by its
 * content type instead of its position.
 *
 * ## Why the message is parsed here and not by ext-imap
 *
 * Two reasons, and the second is the one that matters. `imap_fetchstructure`
 * only describes the top level cheaply, and re-walking it means one network
 * round trip per part. And a parser that takes a string can be tested against
 * whole real messages — the previous implementation could only be tested
 * against a live IMAP server, so in practice it was never tested at all.
 *
 * Everything here treats its input as hostile: mail is unauthenticated, and a
 * message with forty nested boundaries is a denial of service, not a bug
 * report. Depth and part count are both bounded.
 */
final class MimeMessage
{
    /**
     * Deeper than any real message and shallow enough that a malicious one
     * cannot exhaust the stack. Six levels covers mixed → related →
     * alternative with room to spare.
     */
    private const MAX_DEPTH = 6;

    /** Total parts examined across the whole tree. */
    private const MAX_PARTS = 64;

    private function __construct(
        private readonly ?string $html,
        private readonly ?string $text,
    ) {}

    public static function parse(string $raw): self
    {
        $budget = self::MAX_PARTS;
        $parts  = self::walk($raw, 0, $budget);

        $html = null;
        $text = null;

        foreach ($parts as [$type, $content]) {
            if ($html === null && $type === 'text/html') {
                $html = $content;
            } elseif ($text === null && $type === 'text/plain') {
                $text = $content;
            }
        }

        return new self($html, $text);
    }

    /** Decoded, UTF-8 `text/html` body, or null when the message has none. */
    public function html(): ?string
    {
        return $this->html;
    }

    /** Decoded, UTF-8 `text/plain` body, or null when the message has none. */
    public function text(): ?string
    {
        return $this->text;
    }

    /**
     * @return list<array{0:string, 1:string}> [content-type, decoded content]
     */
    private static function walk(string $raw, int $depth, int &$budget): array
    {
        if ($depth > self::MAX_DEPTH || $budget <= 0) {
            return [];
        }
        $budget--;

        [$headerBlock, $body] = self::splitOnBlankLine($raw);
        $headers              = self::headers($headerBlock);
        [$type, $params]      = self::contentType($headers);

        if (str_starts_with($type, 'multipart/')) {
            $boundary = (string) ($params['boundary'] ?? '');
            if ($boundary === '') {
                return [];
            }

            $collected = [];
            foreach (self::splitOnBoundary($body, $boundary) as $chunk) {
                foreach (self::walk($chunk, $depth + 1, $budget) as $part) {
                    $collected[] = $part;
                }
            }

            return $collected;
        }

        if ($type !== 'text/html' && $type !== 'text/plain') {
            return [];
        }

        // An attached .html or .txt is a document the sender chose to send,
        // not the message body. Reading one as the body is how an extractor
        // ends up parsing whatever a stranger attached.
        $disposition = strtolower((string) ($headers['content-disposition'] ?? ''));
        if (str_starts_with(ltrim($disposition), 'attachment')) {
            return [];
        }

        $content = self::decodeTransfer($body, (string) ($headers['content-transfer-encoding'] ?? ''));
        $content = self::toUtf8($content, (string) ($params['charset'] ?? ''));

        return trim($content) === '' ? [] : [[$type, $content]];
    }

    /** @return array{0:string, 1:string} */
    private static function splitOnBlankLine(string $raw): array
    {
        $crlf = strpos($raw, "\r\n\r\n");
        $lf   = strpos($raw, "\n\n");

        if ($crlf === false && $lf === false) {
            return [$raw, ''];
        }
        if ($crlf === false || ($lf !== false && $lf < $crlf)) {
            return [substr($raw, 0, (int) $lf), substr($raw, (int) $lf + 2)];
        }

        return [substr($raw, 0, $crlf), substr($raw, $crlf + 4)];
    }

    /**
     * Header names lowercased, continuation lines unfolded.
     *
     * @return array<string, string>
     */
    private static function headers(string $block): array
    {
        $out     = [];
        $current = null;

        foreach (preg_split('/\r\n|\n|\r/', $block) ?: [] as $line) {
            if ($line === '') {
                continue;
            }

            if ($current !== null && ($line[0] === ' ' || $line[0] === "\t")) {
                $out[$current] .= ' '.trim($line);

                continue;
            }

            $colon = strpos($line, ':');
            if ($colon === false) {
                $current = null;

                continue;
            }

            $current       = strtolower(trim(substr($line, 0, $colon)));
            $out[$current] = trim(substr($line, $colon + 1));
        }

        return $out;
    }

    /**
     * @param  array<string, string>  $headers
     * @return array{0:string, 1:array<string, string>}
     */
    private static function contentType(array $headers): array
    {
        // RFC 2045: absent Content-Type means text/plain, and a great many
        // plain-text messages simply omit it.
        $raw    = $headers['content-type'] ?? 'text/plain';
        $pieces = explode(';', $raw);
        $type   = strtolower(trim((string) array_shift($pieces)));

        $params = [];
        foreach ($pieces as $piece) {
            $eq = strpos($piece, '=');
            if ($eq === false) {
                continue;
            }
            $key = strtolower(trim(substr($piece, 0, $eq)));
            if ($key === '') {
                continue;
            }
            $params[$key] = trim(trim(substr($piece, $eq + 1)), "\"'");
        }

        return [$type, $params];
    }

    /**
     * Split a multipart body on its boundary.
     *
     * An unterminated final part is kept rather than discarded — a truncated
     * message is still worth reading, and refusing it would turn a delivery
     * hiccup into "no reset email arrived".
     *
     * @return list<string>
     */
    private static function splitOnBoundary(string $body, string $boundary): array
    {
        $delimiter = '--'.$boundary;
        $parts     = [];
        $buffer    = null;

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
                    $buffer  = null;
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

    private static function decodeTransfer(string $body, string $encoding): string
    {
        return match (strtolower(trim($encoding))) {
            'base64' => (string) base64_decode((string) preg_replace('/\s+/', '', $body), false),
            // Also rejoins soft line breaks — the encoder splits a long URL
            // with a trailing `=` about every 76 characters, which is why a
            // six-digit code survived this path and a reset link did not.
            'quoted-printable' => quoted_printable_decode($body),
            default            => $body,
        };
    }

    private static function toUtf8(string $value, string $charset): string
    {
        $charset = strtolower(trim($charset));

        if ($charset === '' || in_array($charset, ['utf-8', 'utf8', 'us-ascii', 'ascii'], true)) {
            return $value;
        }

        // An unknown charset label throws on PHP 8.4, and mbstring's table is
        // narrower than it looks — this build knows Windows-1251/2/4 and not
        // Windows-1256, which is the one an Arabic mail client reaches for.
        try {
            $converted = mb_convert_encoding($value, 'UTF-8', $charset);
            if ($converted !== '') {
                return $converted;
            }
        } catch (\Throwable) {
            // Fall through to iconv, which carries the fuller table.
        }

        // //IGNORE so one bad byte costs a character rather than the message.
        $converted = @iconv($charset, 'UTF-8//IGNORE', $value);

        // Worth scanning as-is if neither knew the label: a URL is ASCII
        // whatever the prose around it is written in.
        return is_string($converted) && $converted !== '' ? $converted : $value;
    }
}
