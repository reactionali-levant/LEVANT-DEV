<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\SmartImport;

use RuntimeException;

/**
 * Appends one bounded JSON line per row.
 *
 * Deliberately a handle rather than an array plus one write at the end: the point
 * of the artifact is that a 10,000-row analysis never holds 10,000 rows in
 * memory, and buffering them here to "write once" would put them straight back.
 *
 * Each line is length-checked. A single pathological row cannot produce a
 * multi-megabyte line that then has to be read back into a string — the row is
 * truncated to a marker instead, which is honest and bounded.
 */
final class SmartImportArtifactWriter
{
    private const MAX_LINE_BYTES = 4096;

    /** @var resource|null */
    private $handle;

    public function __construct(string $path)
    {
        $directory = dirname($path);
        if (! is_dir($directory) && ! mkdir($directory, 0775, true) && ! is_dir($directory)) {
            throw new RuntimeException('import_storage_failed');
        }

        $handle = fopen($path, 'wb');
        if ($handle === false) {
            throw new RuntimeException('import_storage_failed');
        }
        $this->handle = $handle;
    }

    /** @param array<string,mixed> $row */
    public function write(array $row): void
    {
        if ($this->handle === null) {
            throw new RuntimeException('import_storage_failed');
        }

        $line = json_encode($row, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($line === false || strlen($line) > self::MAX_LINE_BYTES) {
            // Keep the row number and say plainly that the detail was dropped.
            $line = (string) json_encode([
                'row' => $row['row'] ?? 0,
                'status' => 'detail_truncated',
            ]);
        }

        fwrite($this->handle, $line."\n");
    }

    public function close(): void
    {
        if ($this->handle !== null) {
            fclose($this->handle);
            $this->handle = null;
        }
    }
}
