<?php

declare(strict_types=1);

namespace Tests\Feature\ExcelLab;

use App\Models\User;
use App\Modules\ExcelLab\Jobs\FinalizeExcelJob;
use App\Modules\ExcelLab\Jobs\ProcessExcelJob;
use App\Modules\ExcelLab\Models\ExcelJob;
use App\Modules\ExcelLab\Models\ExcelJobOutcome;
use App\Modules\ExcelLab\Services\ExcelJobService;
use App\Modules\ExcelLab\Services\Storage\ExcelStorage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use Tests\TestCase;

/**
 * End-to-end pipeline test for bulk-price-update-v1 — pressure-tests
 * the template foundation against a real workflow that is shaped
 * differently from inventory-update-v1.
 *
 * Asserts:
 *   - job reaches ready via parse → match → preview → confirm → write → verify;
 *   - matched / unmatched / ambiguous records are surfaced as ExcelJobOutcome rows;
 *   - the output XLSX has the price cell updated for the matched SKU AND
 *     the unmatched SKU's row is unchanged AND a duplicate-SKU ambiguous
 *     record was skipped (its row keeps the original value);
 *   - protected (sku, product_name) cells are NEVER overwritten.
 */
class BulkPriceUpdatePipelineTest extends TestCase
{
    use RefreshDatabase;

    public function test_full_pipeline_with_mixed_outcomes(): void
    {
        $user = User::factory()->create(['email' => 'bulk-price-pipeline@example.test']);
        $referencePath = $this->buildReferenceWorkbook();
        $inputPath     = $this->buildInputCsv();

        /** @var ExcelJobService $jobs */
        $jobs = app(ExcelJobService::class);
        $job = $jobs->create(
            actor: $user,
            formatKey: 'bulk-price-update-v1',
            sourceTempPath: $inputPath,
            sizeBytes: filesize($inputPath) ?: 0,
            extension: 'csv',
            retainInput: false,
            referenceTempPath: $referencePath,
            referenceSize: filesize($referencePath) ?: 0,
            referenceExtension: 'xlsx',
        );

        ProcessExcelJob::dispatchSync($job->uuid);
        $job->refresh();
        $this->assertSame(ExcelJob::STATE_AWAITING_CONFIRM, $job->state,
            'Pipeline must pause at preview (capability supportsPreview=true).');

        FinalizeExcelJob::dispatchSync($job->uuid);
        $job->refresh();
        $this->assertSame(ExcelJob::STATE_READY, $job->state);
        $this->assertSame(4, $job->parsed_count);
        $this->assertSame(2, $job->matched_count, 'Two SKUs match unique workbook rows');
        $this->assertSame(1, $job->ambiguous_count, 'One SKU appears twice in the workbook');
        $this->assertSame(1, $job->error_count, 'One input row has a non-numeric price');

        // Outcome breakdown.
        $byStatus = ExcelJobOutcome::where('excel_job_id', $job->id)
            ->get()
            ->groupBy('status')
            ->map(static fn ($g) => $g->count())
            ->all();
        $this->assertSame(2, $byStatus['matched']   ?? 0);
        $this->assertSame(1, $byStatus['ambiguous'] ?? 0);
        $this->assertSame(1, $byStatus['error']     ?? 0);

        // Output verification.
        /** @var ExcelStorage $storage */
        $storage = app(ExcelStorage::class);
        $output = $storage->resolveExisting((string) $job->output_path, ExcelStorage::KIND_OUTPUT);
        $this->assertNotNull($output);

        $reader = IOFactory::createReader('Xlsx');
        $reader->setReadDataOnly(true);
        $book = $reader->load($output);
        $sheet = $book->getActiveSheet();

        // Header row + columns: A=SKU, B=Product, C=Price.
        $this->assertSame('SKU',        (string) $sheet->getCell('A1')->getValue());
        $this->assertSame('Product',    (string) $sheet->getCell('B1')->getValue());
        $this->assertSame('Price',      (string) $sheet->getCell('C1')->getValue());

        // Row 2 (SKU-001): matched → price updated to 49.99.
        $this->assertSame('SKU-001',    (string) $sheet->getCell('A2')->getValue());
        $this->assertSame('Widget',     (string) $sheet->getCell('B2')->getValue(),
            'Protected product_name column must NEVER be written.');
        $this->assertSame('49.99', (string) $sheet->getCell('C2')->getValue());

        // Row 3 (SKU-002): NOT in input — must remain unchanged.
        // (PhpSpreadsheet round-trips `15.00` as the numeric `15` —
        //  XLSX stores numbers without trailing-zero formatting unless
        //  the cell carries an explicit number-format string.)
        $this->assertSame('SKU-002',    (string) $sheet->getCell('A3')->getValue());
        $this->assertSame('15',         (string) $sheet->getCell('C3')->getValue());

        // Rows 4 & 5 (SKU-DUP both): ambiguous, no write.
        $this->assertSame('SKU-DUP',    (string) $sheet->getCell('A4')->getValue());
        $this->assertSame('100',        (string) $sheet->getCell('C4')->getValue());
        $this->assertSame('SKU-DUP',    (string) $sheet->getCell('A5')->getValue());
        $this->assertSame('100',        (string) $sheet->getCell('C5')->getValue());

        // Row 6 (SKU-009): matched → price updated.
        $this->assertSame('SKU-009',    (string) $sheet->getCell('A6')->getValue());
        $this->assertSame('77.77',      (string) $sheet->getCell('C6')->getValue());
    }

    public function test_workbook_without_required_columns_marks_every_record_error(): void
    {
        $user = User::factory()->create(['email' => 'bulk-price-no-headers@example.test']);

        // Reference XLSX with NO recognisable headers.
        $book = new Spreadsheet();
        $book->getActiveSheet()->setTitle('Prices');
        $book->getActiveSheet()->setCellValue('A1', 'Random');
        $book->getActiveSheet()->setCellValue('B1', 'Stuff');
        $referencePath = tempnam(sys_get_temp_dir(), 'bulk-price-noheaders-') . '.xlsx';
        IOFactory::createWriter($book, 'Xlsx')->save($referencePath);
        $book->disconnectWorksheets();

        $inputPath = $this->buildInputCsv();

        /** @var ExcelJobService $jobs */
        $jobs = app(ExcelJobService::class);
        $job = $jobs->create(
            actor: $user,
            formatKey: 'bulk-price-update-v1',
            sourceTempPath: $inputPath,
            sizeBytes: filesize($inputPath) ?: 0,
            extension: 'csv',
            retainInput: false,
            referenceTempPath: $referencePath,
            referenceSize: filesize($referencePath) ?: 0,
            referenceExtension: 'xlsx',
        );

        ProcessExcelJob::dispatchSync($job->uuid);
        $job->refresh();

        // No matched records → no preview → orchestrator's "no plan"
        // path marks job processed with empty output.
        $this->assertSame(ExcelJob::STATE_READY, $job->state);
        $this->assertNull($job->output_path);
        $this->assertSame(4, $job->parsed_count);
        $this->assertSame(0, $job->matched_count);

        $errorCount = ExcelJobOutcome::where('excel_job_id', $job->id)
            ->where('status', ExcelJobOutcome::STATUS_ERROR)
            ->count();
        $this->assertSame(4, $errorCount, 'Every input record must surface as error when template cannot apply.');
    }

    private function buildReferenceWorkbook(): string
    {
        $book = new Spreadsheet();
        $sheet = $book->getActiveSheet();
        $sheet->setTitle('Prices');
        $sheet->setCellValue('A1', 'SKU');
        $sheet->setCellValue('B1', 'Product');
        $sheet->setCellValue('C1', 'Price');

        $sheet->setCellValue('A2', 'SKU-001');
        $sheet->setCellValue('B2', 'Widget');
        $sheet->setCellValue('C2', 19.99);

        $sheet->setCellValue('A3', 'SKU-002');
        $sheet->setCellValue('B3', 'Gadget');
        $sheet->setCellValue('C3', 15.00);

        $sheet->setCellValue('A4', 'SKU-DUP');
        $sheet->setCellValue('B4', 'Duplicate One');
        $sheet->setCellValue('C4', 100.00);
        $sheet->setCellValue('A5', 'SKU-DUP');
        $sheet->setCellValue('B5', 'Duplicate Two');
        $sheet->setCellValue('C5', 100.00);

        $sheet->setCellValue('A6', 'SKU-009');
        $sheet->setCellValue('B6', 'Sprocket');
        $sheet->setCellValue('C6', 50.00);

        $path = tempnam(sys_get_temp_dir(), 'bulk-price-ref-') . '.xlsx';
        IOFactory::createWriter($book, 'Xlsx')->save($path);
        $book->disconnectWorksheets();
        return $path;
    }

    private function buildInputCsv(): string
    {
        $contents = "sku,price\n"
                  . "SKU-001,49.99\n"        // matched
                  . "SKU-DUP,99.99\n"        // ambiguous (duplicate SKU in workbook)
                  . "SKU-009,77.77\n"        // matched
                  . "SKU-008,not_a_number\n" // error: non-numeric price
                  ;
        $path = tempnam(sys_get_temp_dir(), 'bulk-price-input-') . '.csv';
        file_put_contents($path, $contents);
        return $path;
    }
}
