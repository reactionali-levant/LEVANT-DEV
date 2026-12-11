<?php

declare(strict_types=1);

namespace Tests\Feature\ExcelLab;

use App\Modules\ExcelLab\Services\Workbook\PhpSpreadsheet\PhpSpreadsheetVerifier;
use App\Modules\ExcelLab\Services\Workbook\PhpSpreadsheet\PhpSpreadsheetWriter;
use App\Modules\ExcelLab\Services\Workbook\WritePlan;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use Tests\TestCase;

/**
 * Pins the writer + verifier numeric round-trip contract.
 *
 * Production symptom: bulk-price-update-v1 jobs were dying with
 * verify_failed because `15.00` written through PhpSpreadsheet's value
 * binder gets stored as float `15`, which the strict string-equality
 * verifier saw as a mismatch (`'15' !== '15.00'`). Same for `49.90 →
 * 49.9`. Neither was a real difference — the cell was correctly
 * written; the verifier was over-strict.
 *
 * The fix introduces WritePlan::TYPE_NUMERIC: the writer stores via
 * setValueExplicit(float, TYPE_NUMERIC), and the verifier compares
 * with `|a - b| < 1e-9` instead of strict string equality. Strict
 * comparison stays the default for string-typed entries (inventory-
 * update's MIME-decoded text, JSON arrays, multi-line invoice rows).
 */
class NumericVerifyRoundTripTest extends TestCase
{
    public function test_numeric_15_dot_00_passes_verification(): void
    {
        $reference = $this->makeReferenceWorkbook(['Sheet1' => [['header'], ['placeholder']]]);
        $output    = $reference . '.out.xlsx';

        $plan = new WritePlan('Sheet1', [[
            'sheet' => 'Sheet1', 'column' => 'A', 'row' => 2,
            'value' => '15.00', 'mode' => WritePlan::MODE_OVERWRITE,
            'valueType' => WritePlan::TYPE_NUMERIC,
        ]]);

        (new PhpSpreadsheetWriter())->write($reference, $plan, $output);
        $mismatches = (new PhpSpreadsheetVerifier())->verify($output, $plan);

        $this->assertSame([], $mismatches, 'Numeric 15.00 must verify even when stored as 15');

        // Belt-and-braces: the cell really is numeric on disk.
        $this->assertEqualsWithDelta(15.0, $this->readCellRaw($output, 'Sheet1', 'A2'), 1e-9);

        @unlink($reference); @unlink($output);
    }

    public function test_numeric_49_dot_90_passes_verification(): void
    {
        $reference = $this->makeReferenceWorkbook(['Sheet1' => [['header'], ['placeholder']]]);
        $output    = $reference . '.out.xlsx';

        $plan = new WritePlan('Sheet1', [[
            'sheet' => 'Sheet1', 'column' => 'A', 'row' => 2,
            'value' => '49.90', 'mode' => WritePlan::MODE_OVERWRITE,
            'valueType' => WritePlan::TYPE_NUMERIC,
        ]]);

        (new PhpSpreadsheetWriter())->write($reference, $plan, $output);
        $mismatches = (new PhpSpreadsheetVerifier())->verify($output, $plan);

        $this->assertSame([], $mismatches, '49.90 must verify even when stored as 49.9');
        $this->assertEqualsWithDelta(49.9, $this->readCellRaw($output, 'Sheet1', 'A2'), 1e-9);

        @unlink($reference); @unlink($output);
    }

    public function test_numeric_truly_different_value_still_fails_verification(): void
    {
        $reference = $this->makeReferenceWorkbook(['Sheet1' => [['header'], ['placeholder']]]);
        $output    = $reference . '.out.xlsx';

        // Write 15.00, but the verifier is asked to confirm 15.01 → mismatch.
        $writePlan = new WritePlan('Sheet1', [[
            'sheet' => 'Sheet1', 'column' => 'A', 'row' => 2,
            'value' => '15.00', 'mode' => WritePlan::MODE_OVERWRITE,
            'valueType' => WritePlan::TYPE_NUMERIC,
        ]]);
        (new PhpSpreadsheetWriter())->write($reference, $writePlan, $output);

        $verifyPlan = new WritePlan('Sheet1', [[
            'sheet' => 'Sheet1', 'column' => 'A', 'row' => 2,
            'value' => '15.01', 'mode' => WritePlan::MODE_OVERWRITE,
            'valueType' => WritePlan::TYPE_NUMERIC,
        ]]);
        $mismatches = (new PhpSpreadsheetVerifier())->verify($output, $verifyPlan);

        $this->assertCount(1, $mismatches, '15.00 vs 15.01 is a real diff and must surface');
        $this->assertSame('A', $mismatches[0]['column']);
        $this->assertSame(2,   $mismatches[0]['row']);

        @unlink($reference); @unlink($output);
    }

    public function test_string_typed_entry_still_uses_strict_comparison(): void
    {
        // Inventory-update writes MIME-decoded subjects, multi-line invoice
        // strings, etc. — the exact character sequence matters. The string
        // path must remain strict so a stray '15' vs '15.00' would still
        // fail when the column is documented as text.
        $reference = $this->makeReferenceWorkbook(['Sheet1' => [['header'], ['x']]]);
        $output    = $reference . '.out.xlsx';

        // Write '15.00' as a string. PhpSpreadsheet's binder will still
        // coerce a numeric-looking string into a number — we just want
        // to confirm the verifier treats string-typed entries strictly.
        $plan = new WritePlan('Sheet1', [[
            'sheet' => 'Sheet1', 'column' => 'A', 'row' => 2,
            'value' => 'hello-world', 'mode' => WritePlan::MODE_OVERWRITE,
            // valueType absent → defaults to string, which is strict.
        ]]);
        (new PhpSpreadsheetWriter())->write($reference, $plan, $output);

        // Round-trip text matches.
        $this->assertSame([], (new PhpSpreadsheetVerifier())->verify($output, $plan));

        // A different text fails strictly.
        $verifyOther = new WritePlan('Sheet1', [[
            'sheet' => 'Sheet1', 'column' => 'A', 'row' => 2,
            'value' => 'hello-WORLD', 'mode' => WritePlan::MODE_OVERWRITE,
        ]]);
        $this->assertCount(1, (new PhpSpreadsheetVerifier())->verify($output, $verifyOther));

        @unlink($reference); @unlink($output);
    }

    /**
     * Production reproduction: job cc241927-200f-4740-b4be-f221094a6c91
     * (bulk-price-update-v1) failed verification with these four entries:
     *
     *   existing  planned
     *   "250"     "249.99"
     *   "39.99"   "44.50"
     *   "59"      "55.00"
     *   "300"     "285.75"
     *
     * Pre-fix, planned "44.50"/"55.00" round-tripped as "44.5"/"55" and
     * the strict string verifier rejected the file. Pins the production
     * payload so the regression cannot silently come back.
     */
    public function test_production_payload_four_price_writes_pass_verification(): void
    {
        $reference = $this->makeReferenceWorkbook([
            'Sheet1' => [
                ['header'],
                ['250'],   // row 2  — string, like the production input
                [null],    // row 3  (unused)
                ['39.99'], // row 4
                [null],    // row 5
                ['59'],    // row 6
                [null], [null], [null], [null],
                ['300'],   // row 11
            ],
        ]);
        $output = $reference . '.out.xlsx';

        $plan = new WritePlan('Sheet1', [
            ['sheet'=>'Sheet1','column'=>'A','row'=>2, 'value'=>'249.99','mode'=>WritePlan::MODE_OVERWRITE,'valueType'=>WritePlan::TYPE_NUMERIC],
            ['sheet'=>'Sheet1','column'=>'A','row'=>4, 'value'=>'44.50', 'mode'=>WritePlan::MODE_OVERWRITE,'valueType'=>WritePlan::TYPE_NUMERIC],
            ['sheet'=>'Sheet1','column'=>'A','row'=>6, 'value'=>'55.00', 'mode'=>WritePlan::MODE_OVERWRITE,'valueType'=>WritePlan::TYPE_NUMERIC],
            ['sheet'=>'Sheet1','column'=>'A','row'=>11,'value'=>'285.75','mode'=>WritePlan::MODE_OVERWRITE,'valueType'=>WritePlan::TYPE_NUMERIC],
        ]);

        (new PhpSpreadsheetWriter())->write($reference, $plan, $output);
        $mismatches = (new PhpSpreadsheetVerifier())->verify($output, $plan);

        $this->assertSame([], $mismatches,
            'Production-payload prices must verify under typed numeric comparison.');

        // Belt-and-braces: all four cells are numerically what we asked for.
        $this->assertEqualsWithDelta(249.99, $this->readCellRaw($output, 'Sheet1', 'A2'), 1e-9);
        $this->assertEqualsWithDelta(44.50,  $this->readCellRaw($output, 'Sheet1', 'A4'), 1e-9);
        $this->assertEqualsWithDelta(55.00,  $this->readCellRaw($output, 'Sheet1', 'A6'), 1e-9);
        $this->assertEqualsWithDelta(285.75, $this->readCellRaw($output, 'Sheet1', 'A11'), 1e-9);

        @unlink($reference); @unlink($output);
    }

    public function test_empty_actual_against_non_empty_numeric_expected_still_fails(): void
    {
        // Defensive case: if the cell ends up empty/null but we expected a
        // number, that must surface as a mismatch — the epsilon comparison
        // alone would treat empty-as-zero, which would silently pass when
        // the planned value was 0. Numeric verification keeps that strict.
        $reference = $this->makeReferenceWorkbook(['Sheet1' => [['header'], [null]]]);
        $output    = $reference . '.out.xlsx';

        // Don't write anything to A2 — just save the reference as-is.
        // We still need a valid output file, so use an inert plan.
        $emptyPlan = new WritePlan('Sheet1', [[
            'sheet' => 'Sheet1', 'column' => 'B', 'row' => 2,
            'value' => '', 'mode' => WritePlan::MODE_OVERWRITE,
        ]]);
        (new PhpSpreadsheetWriter())->write($reference, $emptyPlan, $output);

        $verifyPlan = new WritePlan('Sheet1', [[
            'sheet' => 'Sheet1', 'column' => 'A', 'row' => 2,
            'value' => '15.00', 'mode' => WritePlan::MODE_OVERWRITE,
            'valueType' => WritePlan::TYPE_NUMERIC,
        ]]);
        $mismatches = (new PhpSpreadsheetVerifier())->verify($output, $verifyPlan);

        $this->assertCount(1, $mismatches, 'Empty cell against expected 15.00 must NOT silently pass');

        @unlink($reference); @unlink($output);
    }

    /**
     * @param  array<string, array<int, array<int, mixed>>>  $sheets  sheetName => rows[col][...]
     */
    private function makeReferenceWorkbook(array $sheets): string
    {
        $spreadsheet = new Spreadsheet();
        $first = true;
        foreach ($sheets as $name => $rows) {
            $sheet = $first ? $spreadsheet->getActiveSheet() : $spreadsheet->createSheet();
            $sheet->setTitle($name);
            foreach ($rows as $r => $cells) {
                foreach ($cells as $c => $value) {
                    if ($value === null) continue;
                    $sheet->setCellValue([$c + 1, $r + 1], $value);
                }
            }
            $first = false;
        }
        $path = tempnam(sys_get_temp_dir(), 'numverify-') . '.xlsx';
        $writer = IOFactory::createWriter($spreadsheet, 'Xlsx');
        $writer->save($path);
        $spreadsheet->disconnectWorksheets();
        return $path;
    }

    private function readCellRaw(string $path, string $sheet, string $coord): mixed
    {
        $reader = IOFactory::createReaderForFile($path);
        $reader->setReadDataOnly(true);
        $spreadsheet = $reader->load($path);
        $worksheet = $spreadsheet->getSheetByName($sheet) ?? $spreadsheet->getActiveSheet();
        $value = $worksheet->getCell($coord)->getValue();
        $spreadsheet->disconnectWorksheets();
        return $value;
    }
}
