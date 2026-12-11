<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\SmartImport;

use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * The private, server-owned, row-level side of a preview.
 *
 * One JSON object per line (JSONL), written as the analysis streams and read back
 * a page at a time. Never assembled into one array, in either direction — that is
 * the entire reason it is not a JSON column.
 *
 * ## What makes it safe
 *
 * The path is derived from the batch reference, which is server-generated. A
 * client never sends a path, never sees one, and cannot influence one, so there
 * is no traversal surface: `pageOf('../../etc/passwd')` cannot be spelled,
 * because the reference is validated as hex before it reaches a path.
 *
 * It lives on the private `account_imports` disk alongside the stored upload, so
 * it is not web-reachable, and it is removed by the same expiry cleanup that
 * removes the upload. Ownership is checked on the batch row, never here — this
 * class knows nothing about actors and should not.
 *
 * JSON encode/decode only. Never `serialize()`: a PHP-serialised payload read
 * back from storage is an object-injection sink, and this file is written by us
 * but read after an arbitrary delay.
 */
final class SmartImportArtifact
{
    private const DISK = 'account_imports';

    /** Guards the reference before it is ever concatenated into a path. */
    private function pathFor(string $reference): string
    {
        if (preg_match('/^[0-9a-f]{40}$/', $reference) !== 1) {
            throw new RuntimeException('invalid_batch_reference');
        }

        return 'previews/'.$reference.'.rows.jsonl';
    }

    public function writer(string $reference): SmartImportArtifactWriter
    {
        return new SmartImportArtifactWriter(
            Storage::disk(self::DISK)->path($this->pathFor($reference)),
        );
    }

    /** False for a reference that is not even shaped like one — never a throw. */
    public function exists(string $reference): bool
    {
        try {
            return Storage::disk(self::DISK)->exists($this->pathFor($reference));
        } catch (RuntimeException) {
            return false;
        }
    }

    public function delete(string $reference): void
    {
        try {
            Storage::disk(self::DISK)->delete($this->pathFor($reference));
        } catch (RuntimeException) {
            // An invalid reference has no artifact to remove.
        }
    }

    /**
     * Whether one artifact row belongs in the requested view.
     *
     * `status` matches either the row's own status (`blocked`, `ready`,
     * `needs_hierarchy`, `duplicate_merged`) or its action (`create`, `update`,
     * `unchanged`), because those are the tabs an operator thinks in and they
     * come from two different fields.
     *
     * @param  array<string,mixed>  $row
     */
    private static function matches(array $row, ?string $status, ?string $search): bool
    {
        if ($status !== null
            && ($row['status'] ?? null) !== $status
            && ($row['action'] ?? null) !== $status) {
            return false;
        }

        return $search === null
            || str_contains((string) ($row['account_number'] ?? ''), $search);
    }

    /**
     * One page of rows, read by seeking through lines rather than loading the file.
     *
     * A malformed line is skipped rather than fatal: the artifact is a display
     * convenience, and the apply step re-reads the original file regardless, so a
     * corrupted artifact must degrade into "fewer rows shown" and never into a
     * crash or a wrong decision.
     *
     * @return array{rows:list<array<string,mixed>>,total:int,page:int,last_page:int}
     */
    public function page(
        string $reference,
        int $page,
        int $perPage,
        ?string $status = null,
        ?string $search = null,
    ): array {
        $path = Storage::disk(self::DISK)->path($this->pathFor($reference));
        if (! is_file($path)) {
            return ['rows' => [], 'total' => 0, 'page' => 1, 'last_page' => 1];
        }

        $page = max(1, $page);
        $perPage = max(1, $perPage);
        $offset = ($page - 1) * $perPage;

        $rows = [];
        $total = 0;
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            return ['rows' => [], 'total' => 0, 'page' => $page, 'last_page' => 1];
        }

        try {
            while (($line = fgets($handle)) !== false) {
                $line = trim($line);
                if ($line === '') {
                    continue;
                }
                $decoded = json_decode($line, true);

                /*
                 * Two different kinds of "not shown", counted differently.
                 *
                 * A line that cannot be decoded is still a row the analysis
                 * wrote, so it counts towards `total` and is simply not
                 * rendered — the artifact is a display convenience and must
                 * degrade into "fewer rows shown" rather than into a crash or a
                 * row count that quietly shrank.
                 *
                 * A line that does not match the filter is not part of this view
                 * at all, so it counts towards nothing. Counting it would offer
                 * the operator pages that are always empty.
                 */
                if (is_array($decoded) && ! self::matches($decoded, $status, $search)) {
                    continue;
                }

                // Counted before the window check, so `total` is the real row
                // count and pagination metadata is honest.
                $index = $total;
                $total++;

                if ($index < $offset || count($rows) >= $perPage) {
                    continue;
                }

                if (is_array($decoded)) {
                    $rows[] = $decoded;
                }
            }
        } finally {
            fclose($handle);
        }

        return [
            'rows' => $rows,
            'total' => $total,
            'page' => $page,
            'last_page' => max(1, (int) ceil($total / $perPage)),
        ];
    }
}
