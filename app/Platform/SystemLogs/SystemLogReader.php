<?php

declare(strict_types=1);

namespace App\Platform\SystemLogs;

/**
 * Reads Laravel log records newest-first, within a fixed budget.
 *
 * ## Why it reads backwards in chunks
 *
 * The log file on the development machine that this was written against is
 * 217 MB. `file_get_contents()` on it is an out-of-memory fatal, and even
 * reading forward to find the end is minutes of I/O for a page that wants the
 * last fifty lines. So the file is read from the END, one chunk at a time, and
 * the scan stops as soon as the page is full.
 *
 * Two budgets bound every request, and they are what make a hostile or simply
 * unlucky filter safe: `$limit` records, and `SCAN_BUDGET_BYTES` of file. A
 * search that matches nothing stops after the byte budget rather than reading
 * 217 MB looking for it, and says so — `exhausted` is false and the UI can
 * offer to continue from the cursor.
 *
 * ## Records, not lines
 *
 * A Laravel record starts with `[2026-09-03 00:59:12] production.ERROR: ` and
 * continues until the next line that does. Stack traces are dozens of lines
 * belonging to the record above them, so a line-per-row viewer shows a page of
 * `#12 ...` fragments and hides the error that produced them.
 *
 * Reading backwards means continuation lines arrive BEFORE their header, so
 * they are held in a buffer until the header appears and then attached to it.
 *
 * ## The cursor is a byte offset
 *
 * A log is append-only, so a byte offset is a stable place to resume from and
 * costs nothing to compute — no re-scanning, no page-number arithmetic that
 * shifts when new lines arrive at the far end of the file.
 */
final class SystemLogReader
{
    /** The most records one request may return, whatever the client asks for. */
    public const MAX_LIMIT = 100;

    public const DEFAULT_LIMIT = 50;

    /**
     * The most file a single request may read.
     *
     * 4 MB is thousands of ordinary records and a few hundred with long stack
     * traces — comfortably more than a page — while remaining a bounded read on
     * a file of any size.
     */
    public const SCAN_BUDGET_BYTES = 4 * 1024 * 1024;

    private const CHUNK_BYTES = 128 * 1024;

    /** `[2026-09-03 00:59:12] production.ERROR: message` — the record header. */
    private const HEADER = '/^\[(\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:[+-]\d{2}:\d{2})?)\]\s+([^\s.]+)\.([A-Z]+):\s?(.*)$/s';

    /** A record longer than this is truncated: a 5 MB trace helps nobody. */
    private const MAX_RECORD_CHARS = 20000;

    public function __construct(
        private readonly LogRedactor $redactor,
        private readonly LogModuleClassifier $modules,
    ) {}

    /**
     * @param  array{level?:string|null,module?:string|null,search?:string|null}  $filters
     * @return array{records:list<array<string,mixed>>,next_cursor:int|null,scanned_bytes:int,exhausted:bool,counts:array<string,int>}
     */
    public function read(string $path, array $filters = [], int $limit = self::DEFAULT_LIMIT, ?int $cursor = null): array
    {
        $limit = max(1, min($limit, self::MAX_LIMIT));
        $size = is_file($path) ? (int) filesize($path) : 0;

        $empty = ['records' => [], 'next_cursor' => null, 'scanned_bytes' => 0, 'exhausted' => true, 'counts' => $this->counts([])];
        if ($size === 0) {
            return $empty;
        }

        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            // Rotated or deleted between listing and reading. An empty page is
            // the honest answer; the catalog will not list it next time.
            return $empty;
        }

        // Where this request starts reading backwards from.
        $position = $cursor !== null && $cursor > 0 && $cursor <= $size ? $cursor : $size;

        $records = [];
        $matched = 0;
        $scanned = 0;
        $tail = '';            // bytes after `$position` not yet split into lines
        $pending = [];         // continuation lines seen before their header
        $exhausted = false;

        try {
            while ($matched < $limit && $position > 0 && $scanned < self::SCAN_BUDGET_BYTES) {
                $take = (int) min(self::CHUNK_BYTES, $position);
                $position -= $take;
                fseek($handle, $position);
                $chunk = (string) fread($handle, $take);
                $scanned += $take;

                $buffer = $chunk.$tail;
                $lines = explode("\n", $buffer);
                // The first element may be a partial line whose start is in the
                // chunk we have not read yet, so it is carried over.
                $tail = $position > 0 ? (string) array_shift($lines) : '';

                for ($i = count($lines) - 1; $i >= 0; $i--) {
                    $line = rtrim($lines[$i], "\r");
                    if ($line === '' && $pending === []) {
                        continue;
                    }

                    if (preg_match(self::HEADER, $line, $m) !== 1) {
                        $pending[] = $line;

                        continue;
                    }

                    $record = $this->build($m, array_reverse($pending));
                    $pending = [];

                    if (! $this->passes($record, $filters)) {
                        continue;
                    }

                    $records[] = $record;
                    $matched++;

                    if ($matched >= $limit) {
                        // Resume from the header we just consumed, so the next
                        // page starts exactly below it.
                        $position += $this->byteOffsetOf($lines, $i);
                        break 2;
                    }
                }
            }

            $exhausted = $position <= 0;
        } finally {
            fclose($handle);
        }

        return [
            'records' => $records,
            'next_cursor' => $exhausted || $position <= 0 ? null : $position,
            'scanned_bytes' => $scanned,
            'exhausted' => $exhausted,
            'counts' => $this->counts($records),
        ];
    }

    /**
     * Bytes from the start of `$lines` up to and including line `$i`.
     *
     * Used to place the cursor immediately below a consumed header rather than
     * at the chunk boundary, so a resumed page neither repeats nor skips.
     *
     * @param  list<string>  $lines
     */
    private function byteOffsetOf(array $lines, int $i): int
    {
        $bytes = 0;
        for ($n = 0; $n < $i; $n++) {
            $bytes += strlen($lines[$n]) + 1;
        }

        return $bytes;
    }

    /**
     * @param  array<int,string>  $m  the header match
     * @param  list<string>  $continuation  lines belonging to this record, in file order
     * @return array<string,mixed>
     */
    private function build(array $m, array $continuation): array
    {
        [$timestamp, $channel, $level, $rest] = [$m[1], $m[2], strtoupper($m[3]), $m[4]];

        $trace = trim(implode("\n", $continuation));
        if (mb_strlen($trace) > self::MAX_RECORD_CHARS) {
            $trace = mb_substr($trace, 0, self::MAX_RECORD_CHARS)."\n… truncated";
        }

        [$message, $context] = $this->splitContext($rest);

        return [
            'timestamp' => $timestamp,
            'channel' => $channel,
            'level' => $level,
            'event' => $this->eventName($message),
            'message' => $this->redactor->redactText($message),
            'module' => $this->modules->classify($message),
            'context' => $this->redactor->redact($context),
            'exception_class' => $this->exceptionClass($message, $context),
            'stack_trace' => $trace === '' ? null : $trace,
        ];
    }

    /**
     * Split `event.name {"a":1}` into the message and its decoded context.
     *
     * Laravel appends the context array as JSON, and Monolog may append a
     * second `{}` for `extra`. Only a trailing JSON OBJECT is taken, and only
     * when it decodes — a message that merely ends in a brace stays a message.
     *
     * @return array{0:string,1:array<string,mixed>|null}
     */
    private function splitContext(string $rest): array
    {
        $rest = rtrim($rest);
        $open = strpos($rest, ' {');
        if ($open === false) {
            return [$rest, null];
        }

        $candidate = substr($rest, $open + 1);
        // Monolog's trailing `[]` for empty extra, and any second object.
        $candidate = (string) preg_replace('/\s*\[\]\s*$/', '', $candidate);

        $decoded = json_decode($candidate, true);
        if (is_array($decoded)) {
            return [rtrim(substr($rest, 0, $open)), $decoded];
        }

        // Malformed context is still information: keep the whole line as the
        // message rather than dropping the half we could not parse.
        return [$rest, null];
    }

    /**
     * The dotted event name, when the message is one.
     *
     * `intake.relay.thread_not_found` is what an operator searches for; a
     * free-text exception message has none and the column stays empty.
     */
    private function eventName(string $message): ?string
    {
        return preg_match('/^([a-z][a-z0-9_]*(?:[.-][a-z0-9_]+)+)$/i', trim(strtok($message, ' ') ?: '')) === 1
            ? trim(strtok($message, ' ') ?: '')
            : null;
    }

    /** @param array<string,mixed>|null $context */
    private function exceptionClass(string $message, ?array $context): ?string
    {
        if (is_array($context)) {
            foreach (['exception_class', 'exception'] as $key) {
                $value = $context[$key] ?? null;
                if (is_string($value) && $value !== '') {
                    // `[object] (RuntimeException(code: 0): …)` — take the class.
                    return preg_match('/\(([A-Za-z0-9_\\\\]+)\(/', $value, $m) === 1 ? $m[1] : $value;
                }
            }
        }

        return preg_match('/^([A-Za-z0-9_\\\\]+(?:Exception|Error))\b/', trim($message), $m) === 1 ? $m[1] : null;
    }

    /**
     * @param  array<string,mixed>  $record
     * @param  array{level?:string|null,module?:string|null,search?:string|null}  $filters
     */
    private function passes(array $record, array $filters): bool
    {
        $level = $filters['level'] ?? null;
        if (is_string($level) && $level !== '' && strtoupper($level) !== $record['level']) {
            return false;
        }

        $module = $filters['module'] ?? null;
        if (is_string($module) && $module !== '' && $module !== $record['module']) {
            return false;
        }

        $search = $filters['search'] ?? null;
        if (is_string($search) && trim($search) !== '') {
            $needle = mb_strtolower(trim($search));
            $haystack = mb_strtolower(implode(' ', [
                (string) $record['message'],
                (string) ($record['exception_class'] ?? ''),
                (string) json_encode($record['context'], JSON_UNESCAPED_UNICODE),
            ]));

            if (! str_contains($haystack, $needle)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Counts for the records this request actually read.
     *
     * Deliberately not totals for the file: counting every error in a 217 MB
     * log is the unbounded read this class exists to avoid. The response says
     * how much was scanned so the UI can label the number honestly.
     *
     * @param  list<array<string,mixed>>  $records
     * @return array<string,int>
     */
    private function counts(array $records): array
    {
        $counts = ['total' => count($records), 'ERROR' => 0, 'WARNING' => 0, 'INFO' => 0, 'DEBUG' => 0];
        foreach ($records as $record) {
            $level = (string) $record['level'];
            if (array_key_exists($level, $counts)) {
                $counts[$level]++;
            }
        }

        return $counts;
    }
}
