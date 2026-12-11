<?php

declare(strict_types=1);

namespace App\Modules\ExcelLab\Services\Workbook;

/**
 * Pure logic for the merge-mode cell composition used by
 * WritePlan::MODE_MERGE_APPEND_DEDUPE.
 *
 * Behaviour: take the existing cell content (which may itself be a
 * newline-joined list), append the new lines, deduplicate while
 * preserving order, and return the joined result. Empty / whitespace-only
 * lines are dropped.
 *
 * This file contains NO I/O — it can be unit-tested against fixed
 * strings without involving PhpSpreadsheet or the filesystem.
 */
final class MergeRules
{
    /**
     * @param  array<int, string>  $newLines
     */
    public static function append(string $existing, array $newLines): string
    {
        $existingLines = self::splitLines($existing);
        foreach ($newLines as $candidate) {
            $candidate = trim((string) $candidate);
            if ($candidate === '') {
                continue;
            }
            $existingLines[] = $candidate;
        }
        $unique = [];
        foreach ($existingLines as $line) {
            if ($line === '') {
                continue;
            }
            if (!in_array($line, $unique, true)) {
                $unique[] = $line;
            }
        }
        return implode("\n", $unique);
    }

    /**
     * @return array<int, string>
     */
    private static function splitLines(string $value): array
    {
        if ($value === '') {
            return [];
        }
        $lines = preg_split('/\r\n|\r|\n/', $value) ?: [];
        return array_map('trim', $lines);
    }
}
