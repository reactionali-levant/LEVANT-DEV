<?php

declare(strict_types=1);

namespace Tests\Feature\ExcelLab;

use App\Models\User;
use App\Modules\ExcelLab\Jobs\InspectWorkbookJob;
use App\Modules\ExcelLab\Models\ExcelJob;
use App\Modules\ExcelLab\Services\Audit\ExcelAuditActions;
use App\Modules\ExcelLab\Services\InspectionService;
use App\Modules\ExcelLab\Services\Storage\ExcelStorage;
use App\Platform\Audit\AuditEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use Tests\TestCase;

/**
 * End-to-end inspection: synthetic XLSX → InspectionService::create()
 * → InspectWorkbookJob::dispatchSync → state=ready, report.json on
 * disk, audit row written with allow-listed metadata only.
 */
class InspectionPipelineTest extends TestCase
{
    use RefreshDatabase;

    public function test_pipeline_reaches_ready_with_persisted_report(): void
    {
        $user = User::factory()->create(['email' => 'inspect-pipeline@example.test']);
        $tempXlsx = $this->buildSyntheticWorkbook();

        /** @var InspectionService $svc */
        $svc = app(InspectionService::class);
        $job = $svc->create($user, $tempXlsx, filesize($tempXlsx) ?: 0, 'xlsx', false);

        InspectWorkbookJob::dispatchSync($job->uuid);
        $job->refresh();

        $this->assertSame(ExcelJob::STATE_READY, $job->state);
        $this->assertSame('workbook-inspect-v1', $job->format_key);
        $this->assertNotNull($job->report_path);
        $this->assertNotNull($job->output_expires_at);

        /** @var ExcelStorage $storage */
        $storage = app(ExcelStorage::class);
        $abs = $storage->resolveExisting($job->report_path, ExcelStorage::KIND_REPORT);
        $this->assertNotNull($abs);

        $report = json_decode((string) file_get_contents($abs), true);
        $this->assertIsArray($report);
        $this->assertSame('xlsx', $report['original_extension']);
        $this->assertSame(2, $report['total_sheets']);
        $this->assertGreaterThanOrEqual(1, $report['hidden_sheets']);
    }

    public function test_audit_row_carries_allow_listed_counts_only(): void
    {
        $user = User::factory()->create(['email' => 'inspect-audit@example.test']);
        $tempXlsx = $this->buildSyntheticWorkbook();

        $job = app(InspectionService::class)->create($user, $tempXlsx, filesize($tempXlsx) ?: 0, 'xlsx', false);
        InspectWorkbookJob::dispatchSync($job->uuid);

        $row = AuditEvent::where('action', ExcelAuditActions::JOB_INSPECTED)->first();
        $this->assertNotNull($row);

        $allowed = [
            'job_uuid', 'duration_ms',
            'total_sheets', 'hidden_sheets', 'total_cells', 'total_formulas',
            'total_merged_ranges', 'named_range_count', 'external_link_count',
            'risk_flag_count', 'has_macros', 'has_external_links',
        ];
        $extra = array_diff(array_keys($row->metadata ?? []), $allowed);
        $this->assertSame([], array_values($extra), 'inspected metadata leaked: ' . implode(',', $extra));

        // Defence-in-depth: serialize and string-search for our
        // synthetic identifiers — should not appear in the audit row.
        $serialised = (string) json_encode($row->metadata ?? []);
        $this->assertStringNotContainsString('SensitiveTitle', $serialised);
        $this->assertStringNotContainsString('SecretSheet',    $serialised);
        $this->assertStringNotContainsString('AccountHeader',  $serialised);
    }

    public function test_input_is_deleted_after_processing_when_retention_off(): void
    {
        $user = User::factory()->create(['email' => 'inspect-input-cleanup@example.test']);
        $tempXlsx = $this->buildSyntheticWorkbook();

        $job = app(InspectionService::class)->create($user, $tempXlsx, filesize($tempXlsx) ?: 0, 'xlsx', false);
        $absInput = storage_path('app/private/' . $job->input_path);
        $this->assertFileExists($absInput);

        InspectWorkbookJob::dispatchSync($job->uuid);
        $job->refresh();

        $this->assertNull($job->input_path);
        $this->assertNotNull($job->input_deleted_at);
        $this->assertFileDoesNotExist($absInput);
    }

    private function buildSyntheticWorkbook(): string
    {
        $book = new Spreadsheet();
        $book->getActiveSheet()->setTitle('SensitiveTitle');
        $book->getActiveSheet()->setCellValue('A1', 'AccountHeader');
        $book->getActiveSheet()->setCellValue('B1', 'Quantity');
        $book->getActiveSheet()->setCellValue('A2', 'ACC-1');
        $book->getActiveSheet()->setCellValue('B2', 100);

        $hidden = $book->createSheet();
        $hidden->setTitle('SecretSheet');
        $hidden->setSheetState(\PhpOffice\PhpSpreadsheet\Worksheet\Worksheet::SHEETSTATE_HIDDEN);
        $hidden->setCellValue('A1', 'k');

        $path = tempnam(sys_get_temp_dir(), 'inspect-pipeline-') . '.xlsx';
        IOFactory::createWriter($book, 'Xlsx')->save($path);
        $book->disconnectWorksheets();
        return $path;
    }
}
