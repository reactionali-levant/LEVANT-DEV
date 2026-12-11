<?php

declare(strict_types=1);

namespace App\Modules\ExcelLab\Services\Workbook\PhpSpreadsheet;

use App\Modules\ExcelLab\Services\Workbook\Contracts\WorkbookWriterContract;
use App\Modules\ExcelLab\Services\Workbook\MergeRules;
use App\Modules\ExcelLab\Services\Workbook\WritePlan;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx as XlsxWriter;
use RuntimeException;
use Throwable;

/**
 * Concrete WorkbookWriter backed by phpoffice/phpspreadsheet.
 *
 * This is one of the THREE files in the module that may import
 * `PhpOffice\PhpSpreadsheet`. ProcessingBoundaryTest guards the seam.
 *
 * Atomic-rename guarantee: the final XLSX is rendered to a temp path
 * (`.tmp.<random>`) under the same directory, then renamed into place.
 * On any error the temp file is unlinked.
 *
 * The reference workbook is opened with the standard reader (read mode)
 * and never mutated on disk — the writer always produces a NEW output
 * file at `$outputAbsolutePath`.
 */
final class PhpSpreadsheetWriter implements WorkbookWriterContract
{
    public function write(string $referenceAbsolutePath, WritePlan $plan, string $outputAbsolutePath): string
    {
        $tempPath = $outputAbsolutePath . '.tmp.' . bin2hex(random_bytes(8));

        try {
            $reader = IOFactory::createReaderForFile($referenceAbsolutePath);
            $spreadsheet = $reader->load($referenceAbsolutePath);

            $worksheet = $spreadsheet->getSheetByName($plan->sheetName)
                ?? $spreadsheet->getActiveSheet();

            foreach ($plan->entries as $entry) {
                $coord = $entry['column'] . $entry['row'];
                $cell  = $worksheet->getCell($coord);
                $value = (string) $entry['value'];
                $type  = $entry['valueType'] ?? WritePlan::TYPE_STRING;

                if ($entry['mode'] === WritePlan::MODE_MERGE_APPEND_DEDUPE) {
                    // Merge mode is always string — preserve existing
                    // content, append the new value on a fresh line, dedupe.
                    $existing = (string) $cell->getValue();
                    $value = MergeRules::append($existing, [$value]);
                    $cell->setValue($value);
                    continue;
                }

                if ($type === WritePlan::TYPE_NUMERIC) {
                    // Bypass the default value binder so PhpSpreadsheet
                    // doesn't cast/round/strip in surprising ways. The
                    // verifier compares numerically for this type, so a
                    // planned `15.00` round-tripping as `15` is fine.
                    $cell->setValueExplicit((float) $value, DataType::TYPE_NUMERIC);
                    continue;
                }

                $cell->setValue($value);
            }

            $writer = new XlsxWriter($spreadsheet);
            $writer->save($tempPath);
            $spreadsheet->disconnectWorksheets();

            if (!@rename($tempPath, $outputAbsolutePath)) {
                throw new RuntimeException('atomic_rename_failed');
            }

            return $outputAbsolutePath;
        } catch (Throwable $e) {
            if (is_file($tempPath)) {
                @unlink($tempPath);
            }
            throw $e;
        }
    }
}
