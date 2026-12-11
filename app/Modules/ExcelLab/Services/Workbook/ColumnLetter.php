<?php

declare(strict_types=1);

namespace App\Modules\ExcelLab\Services\Workbook;

/**
 * Pure 1-indexed column number → Excel letter conversion.
 *
 * Lives in Services/Workbook/ rather than tied to a specific format
 * so any layer that needs the conversion (formats, templates,
 * matchers, planners) can reach it without crossing layering
 * boundaries.
 *
 * No PhpSpreadsheet — that boundary stays inside Services/Workbook/
 * PhpSpreadsheet/ via ProcessingBoundaryTest.
 */
final class ColumnLetter
{
    public static function fromIndex(int $columnIndex): string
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

    private function __construct() {}
}
