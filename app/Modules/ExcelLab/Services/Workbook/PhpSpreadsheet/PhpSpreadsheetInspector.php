<?php

declare(strict_types=1);

namespace App\Modules\ExcelLab\Services\Workbook\PhpSpreadsheet;

use App\Modules\ExcelLab\Services\Workbook\Contracts\WorkbookInspectorContract;
use App\Modules\ExcelLab\Services\Workbook\InspectionReport;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use RuntimeException;
use ZipArchive;

/**
 * Concrete WorkbookInspector backed by phpoffice/phpspreadsheet plus
 * raw ZipArchive checks for macros + external links + bomb defence.
 *
 * This is the FOURTH file in the module that may import
 * `PhpOffice\PhpSpreadsheet`. ProcessingBoundaryTest's allow-listed
 * directory `Services/Workbook/PhpSpreadsheet/` covers it.
 *
 * Defence layering:
 *   1. ZipArchive pre-flight: entry count cap, uncompressed size cap,
 *      compression-ratio cap. PhpSpreadsheet never touches the file
 *      until this passes.
 *   2. ZIP-entry probes: detect xl/vbaProject.bin (macros) and
 *      xl/externalLinks/* (external workbook links). These are cheap,
 *      reliable, and don't require parsing the XML.
 *   3. PhpSpreadsheet load with setReadDataOnly(true) — skip styles,
 *      charts, drawings; we only need structural facts and cell types.
 *   4. Per-sheet scan with explicit row caps so a forgotten sheet with
 *      a 1M-row sentinel doesn't OOM the worker.
 */
final class PhpSpreadsheetInspector implements WorkbookInspectorContract
{
    private const MAX_ZIP_ENTRIES        = 5_000;
    private const MAX_UNCOMPRESSED_BYTES = 200 * 1024 * 1024; // 200 MB
    private const MAX_COMPRESSION_RATIO  = 100;
    private const HEADER_GUESS_MAX_ROW   = 10;
    private const FORMULA_SCAN_MAX_ROWS  = 100_000;

    public function inspect(string $absolutePath): InspectionReport
    {
        if (!is_file($absolutePath)) {
            throw new RuntimeException('inspect_input_missing');
        }

        // 1. Pre-flight as a ZIP. XLSX is just a ZIP container.
        [$hasMacros, $externalLinkEntries] = $this->preflightZip($absolutePath);

        // 2. Open with PhpSpreadsheet, read-only.
        $reader = IOFactory::createReaderForFile($absolutePath);
        $reader->setReadDataOnly(true);
        $spreadsheet = $reader->load($absolutePath);

        $sheetSummaries = [];
        $totalCells     = 0;
        $totalFormulas  = 0;
        $totalMerged    = 0;
        $hiddenSheets   = 0;

        foreach ($spreadsheet->getAllSheets() as $sheet) {
            $summary = $this->summariseSheet($sheet);
            $sheetSummaries[] = $summary;
            $totalCells    += $summary['max_row'] * $summary['max_column'];
            $totalFormulas += $summary['formula_count'];
            $totalMerged   += $summary['merged_count'];
            if ($summary['hidden']) {
                $hiddenSheets++;
            }
        }

        $namedRanges = $this->collectNamedRanges($spreadsheet);

        // External-link URLs (best-effort; we have the entry list, so
        // just expose the entry count + the entry filenames as the
        // "evidence" rather than parsing the underlying URLs — keeps
        // us out of XML-parsing risk surface for v1).
        $externalLinkUrls = $externalLinkEntries;

        $riskFlags = $this->computeRiskFlags(
            $hasMacros,
            $externalLinkEntries !== [],
            $sheetSummaries,
            $hiddenSheets,
            $totalCells,
            $namedRanges,
        );

        $spreadsheet->disconnectWorksheets();

        return new InspectionReport(
            originalExtension:  strtolower((string) pathinfo($absolutePath, PATHINFO_EXTENSION)),
            hasMacros:          $hasMacros,
            hasExternalLinks:   $externalLinkEntries !== [],
            sheets:             $sheetSummaries,
            namedRanges:        $namedRanges,
            externalLinkUrls:   $externalLinkUrls,
            riskFlags:          $riskFlags,
            totalSheets:        count($sheetSummaries),
            hiddenSheets:       $hiddenSheets,
            totalCells:         $totalCells,
            totalFormulas:      $totalFormulas,
            totalMergedRanges:  $totalMerged,
        );
    }

    /**
     * @return array{0: bool, 1: array<int, string>}  [hasMacros, externalLinkEntries]
     */
    private function preflightZip(string $absolutePath): array
    {
        $zip = new ZipArchive();
        if ($zip->open($absolutePath, ZipArchive::RDONLY) !== true) {
            throw new RuntimeException('inspect_not_a_zip');
        }

        $count = $zip->numFiles;
        if ($count > self::MAX_ZIP_ENTRIES) {
            $zip->close();
            throw new RuntimeException('inspect_too_many_zip_entries');
        }

        $compressedTotal   = 0;
        $uncompressedTotal = 0;
        $hasMacros         = false;
        $externalLinks     = [];

        for ($i = 0; $i < $count; $i++) {
            $stat = $zip->statIndex($i);
            if ($stat === false) {
                continue;
            }
            $compressedTotal   += (int) ($stat['comp_size'] ?? 0);
            $uncompressedTotal += (int) ($stat['size']      ?? 0);

            if ($uncompressedTotal > self::MAX_UNCOMPRESSED_BYTES) {
                $zip->close();
                throw new RuntimeException('inspect_oversized_uncompressed');
            }

            $name = (string) ($stat['name'] ?? '');
            if ($name === 'xl/vbaProject.bin') {
                $hasMacros = true;
            }
            if (str_starts_with($name, 'xl/externalLinks/') && str_ends_with(strtolower($name), '.xml')) {
                $externalLinks[] = basename($name);
            }
        }

        if ($compressedTotal > 0
            && ($uncompressedTotal / $compressedTotal) > self::MAX_COMPRESSION_RATIO) {
            $zip->close();
            throw new RuntimeException('inspect_suspicious_ratio');
        }

        $zip->close();
        return [$hasMacros, array_values(array_unique($externalLinks))];
    }

    /**
     * @return array{name:string, hidden:bool, state:string, max_row:int, max_column:int, merged_count:int, formula_count:int, header_row_guess:?int, header_values:array<int, array{column:string, value:string}>}
     */
    private function summariseSheet(Worksheet $sheet): array
    {
        $state    = $sheet->getSheetState();
        $hidden   = $state !== Worksheet::SHEETSTATE_VISIBLE;
        $maxRow   = $sheet->getHighestRow();
        $maxColLetter = $sheet->getHighestColumn();
        $maxCol   = Coordinate::columnIndexFromString($maxColLetter);
        $merged   = $sheet->getMergeCells();

        // Formula scan — capped to keep a forgotten 1M-row sheet from
        // blowing up the worker. We accept that pathological sheets
        // get an undercount; the cell total still reports the truth.
        $scanRowsTo = min($maxRow, self::FORMULA_SCAN_MAX_ROWS);
        $formulaCount = 0;
        for ($row = 1; $row <= $scanRowsTo; $row++) {
            for ($col = 1; $col <= $maxCol; $col++) {
                $coord = Coordinate::stringFromColumnIndex($col) . $row;
                if (!$sheet->cellExists($coord)) {
                    continue;
                }
                if ($sheet->getCell($coord)->getDataType() === DataType::TYPE_FORMULA) {
                    $formulaCount++;
                }
            }
        }

        [$headerRow, $headerValues] = $this->guessHeaderRow($sheet, $maxRow, $maxCol);

        return [
            'name'            => $sheet->getTitle(),
            'hidden'          => $hidden,
            'state'           => $state,
            'max_row'         => $maxRow,
            'max_column'      => $maxCol,
            'merged_count'    => count($merged),
            'formula_count'   => $formulaCount,
            'header_row_guess' => $headerRow,
            'header_values'   => $headerValues,
        ];
    }

    /**
     * @return array{0: ?int, 1: array<int, array{column:string, value:string}>}
     */
    private function guessHeaderRow(Worksheet $sheet, int $maxRow, int $maxCol): array
    {
        $bestRow = null;
        $bestScore = 0;
        $bestValues = [];
        $cap = (int) min($maxRow, self::HEADER_GUESS_MAX_ROW);

        for ($row = 1; $row <= $cap; $row++) {
            $score = 0;
            $values = [];
            for ($col = 1; $col <= $maxCol; $col++) {
                $coord = Coordinate::stringFromColumnIndex($col) . $row;
                if (!$sheet->cellExists($coord)) {
                    continue;
                }
                $cell = $sheet->getCell($coord);
                $rawValue = $cell->getValue();
                if ($rawValue === null || $rawValue === '') {
                    continue;
                }
                // A header-looking cell is short text, not a formula,
                // not purely numeric. Anything matching that is a +1.
                if ($cell->getDataType() === DataType::TYPE_FORMULA) {
                    continue;
                }
                $value = (string) $rawValue;
                if ($value === '' || mb_strlen($value) > 80) {
                    continue;
                }
                if (is_numeric($value)) {
                    continue;
                }
                $score++;
                $values[] = [
                    'column' => Coordinate::stringFromColumnIndex($col),
                    'value'  => $value,
                ];
            }
            if ($score > $bestScore) {
                $bestScore = $score;
                $bestRow = $row;
                $bestValues = $values;
            }
        }

        // Require at least 2 plausible header cells before we claim a
        // header was "found" — otherwise leave it null.
        if ($bestScore < 2) {
            return [null, []];
        }
        return [$bestRow, $bestValues];
    }

    /**
     * @return array<int, array{name:string, value:string}>
     */
    private function collectNamedRanges($spreadsheet): array
    {
        $out = [];
        foreach ($spreadsheet->getDefinedNames() as $defined) {
            $out[] = [
                'name'  => (string) $defined->getName(),
                'value' => (string) $defined->getValue(),
            ];
        }
        return $out;
    }

    /**
     * @param  array<int, array<string, mixed>>  $sheetSummaries
     * @param  array<int, array{name:string, value:string}>  $namedRanges
     * @return array<int, array{code:string, severity:string, detail?:string}>
     */
    private function computeRiskFlags(
        bool $hasMacros,
        bool $hasExternalLinks,
        array $sheetSummaries,
        int $hiddenSheets,
        int $totalCells,
        array $namedRanges,
    ): array {
        $flags = [];

        if ($hasMacros) {
            $flags[] = [
                'code'     => 'macro_detected',
                'severity' => InspectionReport::SEVERITY_HIGH,
                'detail'   => 'vba_project_present',
            ];
        }
        if ($hasExternalLinks) {
            $flags[] = [
                'code'     => 'external_links_detected',
                'severity' => InspectionReport::SEVERITY_MEDIUM,
            ];
        }
        if ($totalCells > 1_000_000) {
            $flags[] = [
                'code'     => 'oversized',
                'severity' => InspectionReport::SEVERITY_INFO,
            ];
        }
        $totalSheets = count($sheetSummaries);
        if ($totalSheets > 0 && $hiddenSheets * 2 > $totalSheets) {
            $flags[] = [
                'code'     => 'many_hidden_sheets',
                'severity' => InspectionReport::SEVERITY_INFO,
            ];
        }
        foreach ($namedRanges as $r) {
            // Formula-injection-style names (Excel/CSV injection lore).
            // A defined name starting with `=`, `+`, `-`, or `@` is a
            // strong red flag — legitimate Excel names cannot start
            // with these characters.
            if ($r['name'] !== '' && preg_match('/^[=+\-@]/', $r['name']) === 1) {
                $flags[] = [
                    'code'     => 'suspicious_named_range',
                    'severity' => InspectionReport::SEVERITY_HIGH,
                    'detail'   => 'name_starts_with_formula_char',
                ];
                break;
            }
        }
        return $flags;
    }
}
