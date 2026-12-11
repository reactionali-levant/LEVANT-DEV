<?php

declare(strict_types=1);

namespace App\Modules\ExcelLab\Services\Workbook\PhpSpreadsheet;

use App\Modules\ExcelLab\Services\Workbook\Contracts\WorkbookVerifierContract;
use App\Modules\ExcelLab\Services\Workbook\MergeRules;
use App\Modules\ExcelLab\Services\Workbook\WritePlan;
use PhpOffice\PhpSpreadsheet\IOFactory;

/**
 * Concrete Verifier backed by phpoffice/phpspreadsheet.
 *
 * This is one of the THREE files in the module that may import
 * `PhpOffice\PhpSpreadsheet`. ProcessingBoundaryTest guards the seam.
 *
 * Implementation note: the verifier reopens the saved file with a FRESH
 * reader — never reusing in-memory state from the writer. That is the
 * whole point of the post-save check: catch PhpSpreadsheet bugs and
 * filesystem flush issues that an in-memory equality test would miss.
 */
final class PhpSpreadsheetVerifier implements WorkbookVerifierContract
{
    public function verify(string $outputAbsolutePath, WritePlan $plan): array
    {
        $reader = IOFactory::createReaderForFile($outputAbsolutePath);
        $reader->setReadDataOnly(true);
        $spreadsheet = $reader->load($outputAbsolutePath);

        $worksheet = $spreadsheet->getSheetByName($plan->sheetName)
            ?? $spreadsheet->getActiveSheet();

        $mismatches = [];
        foreach ($plan->entries as $entry) {
            $coord    = $entry['column'] . $entry['row'];
            $rawActual = $worksheet->getCell($coord)->getValue();
            $expected  = (string) $entry['value'];
            $type      = $entry['valueType'] ?? WritePlan::TYPE_STRING;

            // Merge-mode entries cannot be compared directly against the
            // raw planned value — the actual cell carries
            // (existing ⊕ planned) deduped lines. The contract for
            // merge-mode is "the planned value is at least one of the
            // lines"; verify that.
            if ($entry['mode'] === WritePlan::MODE_MERGE_APPEND_DEDUPE) {
                $actual = (string) $rawActual;
                $merged = MergeRules::append($expected, []);  // normalize
                $lines  = preg_split('/\r\n|\r|\n/', $actual) ?: [];
                $hit = false;
                foreach ($lines as $line) {
                    if (trim($line) === trim($merged)) {
                        $hit = true;
                        break;
                    }
                }
                if (!$hit) {
                    $mismatches[] = [
                        'sheet'    => $plan->sheetName,
                        'column'   => $entry['column'],
                        'row'      => $entry['row'],
                        'expected' => $merged,
                        'actual'   => $actual,
                    ];
                }
                continue;
            }

            if ($type === WritePlan::TYPE_NUMERIC) {
                if (!self::numericMatches($expected, $rawActual)) {
                    $mismatches[] = [
                        'sheet'    => $plan->sheetName,
                        'column'   => $entry['column'],
                        'row'      => $entry['row'],
                        'expected' => $expected,
                        'actual'   => (string) $rawActual,
                    ];
                }
                continue;
            }

            $actual = (string) $rawActual;
            if ($actual !== $expected) {
                $mismatches[] = [
                    'sheet'    => $plan->sheetName,
                    'column'   => $entry['column'],
                    'row'      => $entry['row'],
                    'expected' => $expected,
                    'actual'   => $actual,
                ];
            }
        }

        $spreadsheet->disconnectWorksheets();
        return $mismatches;
    }

    /**
     * Decimal-safe equality for numeric-typed entries.
     *
     * Two numerics match when |a - b| < 1e-9 — that absorbs the
     * common Excel/PhpSpreadsheet round-trips like `15.00 ↔ 15` and
     * `49.90 ↔ 49.9` without admitting actual differences (15.00 vs
     * 15.01 is 1e-2, well above the threshold).
     *
     * Strict guards beyond the epsilon:
     *   - empty actual against non-empty expected fails (the cell was
     *     not written or got cleared somewhere).
     *   - non-numeric actual against numeric expected fails (the
     *     binder produced a string-typed cell instead of a number).
     */
    private static function numericMatches(string $expected, mixed $actual): bool
    {
        if ($expected === '') {
            return $actual === null || $actual === '';
        }
        if ($actual === null || $actual === '') {
            return false;
        }
        if (!is_numeric($actual) || !is_numeric($expected)) {
            return false;
        }
        return abs(((float) $actual) - ((float) $expected)) < 1e-9;
    }
}
