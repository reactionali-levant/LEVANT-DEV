<?php

declare(strict_types=1);

namespace App\Modules\ExcelLab\Services\Formats\BulkPriceUpdateV1;

use RuntimeException;

/**
 * CSV / TXT → records for bulk-price-update-v1.
 *
 * Accepts one of two shapes:
 *
 *   1. CSV with header row:
 *        sku,price
 *        SKU-001,29.99
 *        SKU-002,45.50
 *
 *   2. CSV without header row:
 *        SKU-001,29.99
 *        SKU-002,45.50
 *
 * The header is detected by checking whether the first row's first
 * cell, after normalisation, matches one of the SKU column's aliases.
 * If yes, skip it; if no, treat row 1 as data.
 *
 * Per-record shape:
 *   { sku: string, price: string, _line: int }
 *
 * `_line` is the 1-based line number of the source row, used only for
 * outcome detail codes (e.g. `parse_error_line_42`) — never any of
 * the field VALUES leak into audit metadata.
 *
 * NOTE: This file is pure (no I/O dependencies, no DB). Audit-safe
 * outcome codes are stable strings only.
 */
final class Parser
{
    private const HEADER_FIRST_CELL_HINTS = ['sku', 'item code', 'الرمز', 'رمز المنتج', 'كود الصنف'];

    /**
     * @return array{0: list<array{sku:string, price:string, _line:int}>, 1: list<string>}
     */
    public static function parse(string $absolutePath): array
    {
        $handle = @fopen($absolutePath, 'r');
        if ($handle === false) {
            throw new RuntimeException('input_unreadable');
        }

        $records = [];
        $warnings = [];
        $line = 0;
        $headerSkipped = false;

        try {
            while (($row = fgetcsv($handle, 4096, ',', '"', '\\')) !== false) {
                $line++;
                if ($row === [null] || $row === [false]) {
                    continue;
                }
                // Skip blank lines.
                $nonEmpty = false;
                foreach ($row as $cell) {
                    if ($cell !== null && trim((string) $cell) !== '') {
                        $nonEmpty = true;
                        break;
                    }
                }
                if (!$nonEmpty) {
                    continue;
                }

                if (!$headerSkipped && self::looksLikeHeader($row)) {
                    $headerSkipped = true;
                    continue;
                }
                $headerSkipped = true; // After the first non-blank row, never skip again.

                if (count($row) < 2) {
                    $warnings[] = 'parse_short_row_line_' . $line;
                    continue;
                }
                $sku   = trim((string) ($row[0] ?? ''));
                $price = trim((string) ($row[1] ?? ''));

                $records[] = [
                    'sku'   => $sku,
                    'price' => $price,
                    '_line' => $line,
                ];
            }
        } finally {
            fclose($handle);
        }

        return [$records, $warnings];
    }

    /**
     * @param  array<int, mixed>  $row
     */
    private static function looksLikeHeader(array $row): bool
    {
        $first = $row[0] ?? null;
        if (!is_string($first)) {
            return false;
        }
        $normalised = self::normalise($first);
        return in_array($normalised, self::HEADER_FIRST_CELL_HINTS, true);
    }

    private static function normalise(string $value): string
    {
        $value = trim($value);
        $value = (string) preg_replace('/\s+/u', ' ', $value);
        if (function_exists('mb_strtolower')) {
            $value = mb_strtolower($value, 'UTF-8');
        } else {
            $value = strtolower($value);
        }
        return $value;
    }
}
