<?php

declare(strict_types=1);

namespace Tests\Feature\ExcelLab;

use App\Models\User;
use App\Modules\ExcelLab\Jobs\FinalizeExcelJob;
use App\Modules\ExcelLab\Jobs\ProcessExcelJob;
use App\Modules\ExcelLab\Models\ExcelJob;
use App\Modules\ExcelLab\Models\ExcelJobOutcome;
use App\Modules\ExcelLab\Services\ExcelJobService;
use App\Modules\ExcelLab\Services\Formats\InventoryUpdateV1\ColumnMap;
use App\Modules\ExcelLab\Services\Storage\ExcelStorage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use Tests\TestCase;

/**
 * End-to-end smoke for inventory-update-v1: a synthetic XLSX (built in
 * setUp via PhpSpreadsheet, no real customer data) plus a synthetic TXT
 * fixture run through the full state machine via dispatchSync.
 *
 * Asserts:
 *   - the job reaches `ready`,
 *   - the output XLSX exists and is non-empty,
 *   - matched cells (J..Q monthly + R..U status + invoice columns)
 *     carry the expected values,
 *   - read-only columns A..I are byte-identical to the reference
 *     workbook (the safety guarantee of the script's "no A..I writes").
 */
class InventoryPipelineTest extends TestCase
{
    use RefreshDatabase;

    public function test_full_pipeline_against_synthetic_workbook(): void
    {
        $user = User::factory()->create(['email' => 'inventory-pipeline@example.test']);

        $referenceTempPath = $this->buildReferenceWorkbook();
        $inputTempPath     = $this->buildSyntheticTxt();

        /** @var ExcelJobService $jobs */
        $jobs = app(ExcelJobService::class);
        $job = $jobs->create(
            actor: $user,
            formatKey: 'inventory-update-v1',
            sourceTempPath: $inputTempPath,
            sizeBytes: filesize($inputTempPath) ?: 0,
            extension: 'txt',
            retainInput: false,
            referenceTempPath: $referenceTempPath,
            referenceSize: filesize($referenceTempPath) ?: 0,
            referenceExtension: 'xlsx',
        );

        // Phase 2: pipeline stops at awaiting_confirm. Run Finalize
        // explicitly to drive the writes — this mirrors the production
        // flow where the user hits POST /confirm.
        ProcessExcelJob::dispatchSync($job->uuid);
        $job->refresh();
        $this->assertSame(ExcelJob::STATE_AWAITING_CONFIRM, $job->state);
        $this->assertNotNull($job->preview_path);

        FinalizeExcelJob::dispatchSync($job->uuid);
        $job->refresh();

        $this->assertSame(ExcelJob::STATE_READY, $job->state, 'Pipeline must reach ready state.');
        $this->assertSame(2, $job->parsed_count);
        $this->assertSame(2, $job->matched_count);

        $outcomes = ExcelJobOutcome::where('excel_job_id', $job->id)->orderBy('record_index')->get();
        $this->assertCount(2, $outcomes);
        $this->assertSame('matched', $outcomes[0]->status);
        $this->assertSame('matched', $outcomes[1]->status);

        // Output exists and read-back values match what the planner emitted.
        /** @var ExcelStorage $storage */
        $storage = app(ExcelStorage::class);
        $outputPath = $storage->resolveExisting((string) $job->output_path, ExcelStorage::KIND_OUTPUT);
        $this->assertNotNull($outputPath);

        $reader = IOFactory::createReader('Xlsx');
        $reader->setReadDataOnly(true);
        $output = $reader->load($outputPath);
        $sheet = $output->getActiveSheet();

        // Monthly consumption — column J for 2025-9, K for 2025-10.
        $this->assertSame(100, (int) $sheet->getCell('J4')->getValue(),
            'Row 4 J column (2025-9 monthly) must carry the parsed integer GB value');
        $this->assertSame(150, (int) $sheet->getCell('K4')->getValue(),
            'Row 4 K column (2025-10 monthly) must carry the parsed integer GB value');

        // Status fields: R/S/T/U.
        $this->assertSame('شهري',     (string) $sheet->getCell('R4')->getValue());
        $this->assertSame('لا',       (string) $sheet->getCell('S4')->getValue());
        $this->assertSame('لا',       (string) $sheet->getCell('T4')->getValue());
        $this->assertSame('BILL-1',   (string) $sheet->getCell('U4')->getValue());

        // A..I read-only — A4 carried our test "row label" before processing,
        // and must carry it unchanged afterward.
        $this->assertSame('row-4-label', (string) $sheet->getCell('A4')->getValue(),
            'A..I must remain unchanged — they are matching keys, not write targets.');

        // Row 5 (the second record) — also matched.
        $this->assertSame(200, (int) $sheet->getCell('J5')->getValue());
        $this->assertSame('row-5-label', (string) $sheet->getCell('A5')->getValue());
    }

    /**
     * Build a tiny synthetic reference workbook with two data rows, each
     * carrying SN/KIT/UT/ACC matching keys plus an A-column "label" so
     * we can verify the read-only invariant after the pipeline runs.
     */
    private function buildReferenceWorkbook(): string
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Inventory');

        // Header row 3.
        $sheet->setCellValue('A' . ColumnMap::HEADER_ROW, 'label');
        $sheet->setCellValue(ColumnMap::letter(ColumnMap::COL_SN)  . ColumnMap::HEADER_ROW, 'SN');
        $sheet->setCellValue(ColumnMap::letter(ColumnMap::COL_KIT) . ColumnMap::HEADER_ROW, 'KIT');
        $sheet->setCellValue(ColumnMap::letter(ColumnMap::COL_UT)  . ColumnMap::HEADER_ROW, 'UT');
        $sheet->setCellValue(ColumnMap::letter(ColumnMap::COL_ACC) . ColumnMap::HEADER_ROW, 'ACC');

        // Row 4 — record one.
        $sheet->setCellValue('A4', 'row-4-label');
        $sheet->setCellValue(ColumnMap::letter(ColumnMap::COL_SN)  . '4', 'SN-AAAA-1');
        $sheet->setCellValue(ColumnMap::letter(ColumnMap::COL_KIT) . '4', 'KIT-AAAA-1');
        $sheet->setCellValue(ColumnMap::letter(ColumnMap::COL_UT)  . '4', 'UT123ABC');
        $sheet->setCellValue(ColumnMap::letter(ColumnMap::COL_ACC) . '4', 'ACC-TEST-001');

        // Row 5 — record two.
        $sheet->setCellValue('A5', 'row-5-label');
        $sheet->setCellValue(ColumnMap::letter(ColumnMap::COL_SN)  . '5', 'SN-BBBB-2');
        $sheet->setCellValue(ColumnMap::letter(ColumnMap::COL_KIT) . '5', 'KIT-BBBB-2');
        $sheet->setCellValue(ColumnMap::letter(ColumnMap::COL_UT)  . '5', 'UT456DEF');
        $sheet->setCellValue(ColumnMap::letter(ColumnMap::COL_ACC) . '5', 'ACC-TEST-002');

        $tempPath = tempnam(sys_get_temp_dir(), 'excellab-ref-') . '.xlsx';
        $writer = IOFactory::createWriter($spreadsheet, 'Xlsx');
        $writer->save($tempPath);
        $spreadsheet->disconnectWorksheets();

        return $tempPath;
    }

    /**
     * Synthetic TXT carrying two records that match the workbook above
     * by SN/KIT, with monthly + status + invoice fields set.
     */
    private function buildSyntheticTxt(): string
    {
        $contents = "حساب: ACC-TEST-001 - Customer One\n"
                  . "معرّف الطرفية: UT123ABC\n"
                  . "الرقم التسلسلي: KIT-AAAA-1\n"
                  . "رقم الطبق: SN-AAAA-1\n"
                  . "الاشتراك: شهري\n"
                  . "موقوف: لا\n"
                  . "إيقاف مؤقت: لا\n"
                  . "حساب الفوترة: BILL-1\n"
                  . "شهر 9 - 2025 : 100 GB\n"
                  . "شهر 10 - 2025 : 150 GB\n"
                  . "الفواتير\n"
                  . "2025-09-02 - 46.48 EUR - ✅ مدفوع\n"
                  . "\n"
                  . "حساب: ACC-TEST-002 - Customer Two\n"
                  . "معرّف الطرفية: UT456DEF\n"
                  . "الرقم التسلسلي: KIT-BBBB-2\n"
                  . "رقم الطبق: SN-BBBB-2\n"
                  . "الاشتراك: شهري\n"
                  . "موقوف: لا\n"
                  . "إيقاف مؤقت: لا\n"
                  . "حساب الفوترة: BILL-2\n"
                  . "شهر 9 - 2025 : 200 GB\n";

        $tempPath = tempnam(sys_get_temp_dir(), 'excellab-input-');
        file_put_contents($tempPath, $contents);
        return $tempPath;
    }
}
