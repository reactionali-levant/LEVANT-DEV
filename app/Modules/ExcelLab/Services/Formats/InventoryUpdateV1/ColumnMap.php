<?php

declare(strict_types=1);

namespace App\Modules\ExcelLab\Services\Formats\InventoryUpdateV1;

/**
 * Column geometry for the inventory-update-v1 workbook.
 *
 * The shape is fixed by v1; if Excel's column layout ever shifts, that
 * shift becomes inventory-update-v2 (a NEW class) — don't edit these
 * constants. Old jobs must remain reproducible.
 *
 * Convention:
 *   - Columns are stored as 1-indexed integers internally and converted
 *     to letters via `letter()` when handed to PhpSpreadsheet / WritePlan.
 *   - Rows are 1-indexed in PhpSpreadsheet's coordinate system.
 *   - `READ_ONLY_COLUMNS` (A..I) are matching keys; the planner refuses
 *     to emit writes against them.
 */
final class ColumnMap
{
    public const HEADER_ROW = 3;
    public const DATA_START_ROW = 4;

    public const COL_SN  = 3;  // C — رقم الطبق
    public const COL_KIT = 4;  // D — الرقم التسلسلي
    public const COL_UT  = 5;  // E — معرّف الطرفية
    public const COL_ACC = 6;  // F — حساب

    public const COL_SUBSCRIPTION = 18;  // R
    public const COL_SUSPENDED    = 19;  // S
    public const COL_PAUSED       = 20;  // T
    public const COL_BILLING_ACC  = 21;  // U

    /** A..I are matching/validation only — never written. */
    public const READ_ONLY_COLUMNS = [1, 2, 3, 4, 5, 6, 7, 8, 9];

    /** @return array<string, int>  "YYYY-MM" → column index */
    public static function monthlyColumns(): array
    {
        return [
            '2025-9'  => 10, // J
            '2025-10' => 11, // K
            '2025-11' => 12, // L
            '2025-12' => 13, // M
            '2026-1'  => 14, // N
            '2026-2'  => 15, // O
            '2026-3'  => 16, // P
            '2026-4'  => 17, // Q
        ];
    }

    /** @return array<string, int>  "YYYY-MM" → column index for the invoice DATE cell */
    public static function invoiceColumns(): array
    {
        return [
            '2024-12' => 22, '2025-1'  => 23, '2025-2'  => 24, '2025-3'  => 25,
            '2025-4'  => 26, '2025-5'  => 27, '2025-6'  => 28, '2025-7'  => 29,
            '2025-8'  => 30, '2025-9'  => 31, '2025-10' => 32, '2025-11' => 33,
            '2025-12' => 34, '2026-1'  => 35, '2026-2'  => 37, '2026-3'  => 39,
            '2026-4'  => 41,
        ];
    }

    /**
     * Parallel "بيان" columns for Jan/Feb/Mar 2026. The main invoice
     * column holds only the date; the bayan column holds amount/status.
     *
     * @return array<string, int>
     */
    public static function bayanColumns(): array
    {
        return [
            '2026-1' => 36,  // AJ
            '2026-2' => 38,  // AL
            '2026-3' => 40,  // AN
        ];
    }

    /** Convert 1-indexed column number to Excel letter. 1=A, 27=AA, … */
    public static function letter(int $columnIndex): string
    {
        if ($columnIndex < 1) {
            return '';
        }
        $letters = '';
        while ($columnIndex > 0) {
            $columnIndex--;
            $letters = chr(65 + ($columnIndex % 26)) . $letters;
            $columnIndex = intdiv($columnIndex, 26);
        }
        return $letters;
    }
}
