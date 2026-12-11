<?php

declare(strict_types=1);

namespace Tests\Feature\ExcelLab;

use App\Models\User;
use App\Modules\ExcelLab\Jobs\FinalizeExcelJob;
use App\Modules\ExcelLab\Jobs\ProcessExcelJob;
use App\Modules\ExcelLab\Models\ExcelJob;
use App\Modules\ExcelLab\Services\ExcelJobService;
use App\Modules\ExcelLab\Services\Formats\InventoryUpdateV1\ColumnMap;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use Tests\TestCase;

/**
 * Performance sanity check — the inventory-update-v1 pipeline must
 * complete a 3000-record run within a generous time bound and without
 * exhausting memory. Acts as a regression guard for accidental
 * quadratic behaviour as the format evolves.
 *
 * The bound is intentionally loose (90s wall, 256MB peak): the goal is
 * to catch order-of-magnitude regressions, not to micro-benchmark.
 *
 * Synthetic data only — every SN/KIT/ACC is invented in this test.
 */
class InventoryPerformanceTest extends TestCase
{
    use RefreshDatabase;

    private const RECORD_COUNT = 3000;
    private const TIME_BUDGET_SECONDS = 90;
    private const MEMORY_BUDGET_BYTES = 256 * 1024 * 1024;

    public function test_3000_record_pipeline_finishes_within_budget(): void
    {
        if (getenv('EXCEL_LAB_SKIP_PERF_TEST') === '1') {
            $this->markTestSkipped('Perf test disabled via EXCEL_LAB_SKIP_PERF_TEST=1');
        }

        $user = User::factory()->create(['email' => 'perf-3000@example.test']);
        [$referencePath, $inputPath] = $this->buildFixtures(self::RECORD_COUNT);

        /** @var ExcelJobService $jobs */
        $jobs = app(ExcelJobService::class);

        $memoryBefore = memory_get_usage(true);
        $start = microtime(true);

        $job = $jobs->create(
            actor: $user,
            formatKey: 'inventory-update-v1',
            sourceTempPath: $inputPath,
            sizeBytes: filesize($inputPath) ?: 0,
            extension: 'txt',
            retainInput: false,
            referenceTempPath: $referencePath,
            referenceSize: filesize($referencePath) ?: 0,
            referenceExtension: 'xlsx',
        );

        ProcessExcelJob::dispatchSync($job->uuid);
        $job->refresh();
        $this->assertSame(ExcelJob::STATE_AWAITING_CONFIRM, $job->state, 'Pipeline must reach awaiting_confirm.');

        $jobs->recordConfirm($job, $user);
        FinalizeExcelJob::dispatchSync($job->uuid);
        $job->refresh();
        $this->assertSame(ExcelJob::STATE_READY, $job->state, 'Pipeline must reach ready after confirm.');

        $elapsed = microtime(true) - $start;
        $peakMem = memory_get_peak_usage(true);

        $this->assertLessThan(
            self::TIME_BUDGET_SECONDS,
            $elapsed,
            sprintf(
                'Pipeline took %.2fs for %d records (budget %ds).',
                $elapsed, self::RECORD_COUNT, self::TIME_BUDGET_SECONDS,
            ),
        );
        $this->assertLessThan(
            self::MEMORY_BUDGET_BYTES,
            $peakMem,
            sprintf('Peak memory %.1fMB exceeded budget.', $peakMem / 1024 / 1024),
        );

        $this->assertSame(self::RECORD_COUNT, (int) $job->parsed_count);
        $this->assertSame(self::RECORD_COUNT, (int) $job->matched_count);
    }

    /**
     * @return array{0:string, 1:string}  [referenceXlsxPath, inputTxtPath]
     */
    private function buildFixtures(int $n): array
    {
        // Reference workbook: header row 3, n data rows starting at row 4.
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Inventory');
        $sheet->setCellValue('A' . ColumnMap::HEADER_ROW, 'label');
        $sheet->setCellValue(ColumnMap::letter(ColumnMap::COL_SN)  . ColumnMap::HEADER_ROW, 'SN');
        $sheet->setCellValue(ColumnMap::letter(ColumnMap::COL_KIT) . ColumnMap::HEADER_ROW, 'KIT');
        $sheet->setCellValue(ColumnMap::letter(ColumnMap::COL_UT)  . ColumnMap::HEADER_ROW, 'UT');
        $sheet->setCellValue(ColumnMap::letter(ColumnMap::COL_ACC) . ColumnMap::HEADER_ROW, 'ACC');

        for ($i = 0; $i < $n; $i++) {
            $row = ColumnMap::DATA_START_ROW + $i;
            $sheet->setCellValue('A' . $row, "label-$i");
            $sheet->setCellValue(ColumnMap::letter(ColumnMap::COL_SN)  . $row, "SN-$i");
            $sheet->setCellValue(ColumnMap::letter(ColumnMap::COL_KIT) . $row, "KIT-$i");
            $sheet->setCellValue(ColumnMap::letter(ColumnMap::COL_UT)  . $row, "UT-$i");
            $sheet->setCellValue(ColumnMap::letter(ColumnMap::COL_ACC) . $row, "ACC-PERF-$i");
        }

        $referencePath = tempnam(sys_get_temp_dir(), 'perf-ref-') . '.xlsx';
        IOFactory::createWriter($spreadsheet, 'Xlsx')->save($referencePath);
        $spreadsheet->disconnectWorksheets();

        // Input TXT: n records, each matching one row.
        $inputPath = tempnam(sys_get_temp_dir(), 'perf-input-');
        $fh = fopen($inputPath, 'w');
        for ($i = 0; $i < $n; $i++) {
            fwrite($fh, "حساب: ACC-PERF-$i - Customer $i\n");
            fwrite($fh, "معرّف الطرفية: UT-$i\n");
            fwrite($fh, "الرقم التسلسلي: KIT-$i\n");
            fwrite($fh, "رقم الطبق: SN-$i\n");
            fwrite($fh, "الاشتراك: شهري\n");
            fwrite($fh, "موقوف: لا\n");
            fwrite($fh, "إيقاف مؤقت: لا\n");
            fwrite($fh, "حساب الفوترة: BILL-$i\n");
            fwrite($fh, "شهر 9 - 2025 : " . (100 + $i) . " GB\n");
            fwrite($fh, "\n");
        }
        fclose($fh);

        return [$referencePath, $inputPath];
    }
}
