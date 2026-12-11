<?php

declare(strict_types=1);

namespace Tests\Feature\ExcelLab;

use App\Models\User;
use App\Modules\ExcelLab\Jobs\FinalizeExcelJob;
use App\Modules\ExcelLab\Jobs\ProcessExcelJob;
use App\Modules\ExcelLab\Models\ExcelJob;
use App\Modules\ExcelLab\Services\Audit\ExcelAuditActions;
use App\Modules\ExcelLab\Services\ExcelJobService;
use App\Modules\ExcelLab\Services\Formats\InventoryUpdateV1\ColumnMap;
use App\Modules\ExcelLab\Services\Storage\ExcelStorage;
use App\Platform\Audit\AuditEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use Tests\TestCase;

/**
 * Phase 2 preview-flow tests against synthetic fixtures.
 *
 * Pins:
 *   - inventory-update-v1 stops at awaiting_confirm with a non-empty plan.
 *   - The plan.json file is persisted under preview/ with a future
 *     preview_expires_at.
 *   - Cancel transitions to failed/cancelled and unlinks artifacts.
 *   - Pruner expires stale awaiting_confirm jobs and stamps preview_expired.
 *   - Confirm + Finalize completes the write and reaches `ready`.
 */
class InventoryPreviewFlowTest extends TestCase
{
    use RefreshDatabase;

    public function test_pipeline_stops_at_awaiting_confirm_with_persisted_plan(): void
    {
        $job = $this->makeJob();
        ProcessExcelJob::dispatchSync($job->uuid);
        $job->refresh();

        $this->assertSame(ExcelJob::STATE_AWAITING_CONFIRM, $job->state);
        $this->assertNotNull($job->preview_path);
        $this->assertNotNull($job->preview_expires_at);
        $this->assertTrue($job->preview_expires_at->isFuture());

        // The plan.json file actually exists on disk under the
        // allow-listed root — and resolves through ExcelStorage.
        /** @var ExcelStorage $storage */
        $storage = app(ExcelStorage::class);
        $abs = $storage->resolveExisting((string) $job->preview_path, ExcelStorage::KIND_PREVIEW);
        $this->assertNotNull($abs);
        $contents = json_decode((string) file_get_contents($abs), true);
        $this->assertIsArray($contents);
        $this->assertArrayHasKey('write_plan', $contents);
        $this->assertArrayHasKey('diff_plan', $contents);
        $this->assertSame('inventory-update-v1', $contents['format_key']);

        // Audit row written for preview_ready with allow-listed metadata.
        $row = AuditEvent::where('action', ExcelAuditActions::JOB_PREVIEW_READY)->first();
        $this->assertNotNull($row);
        $this->assertSame($job->uuid, $row->metadata['job_uuid'] ?? null);
        $this->assertArrayHasKey('changed_count', $row->metadata ?? []);
        $this->assertArrayNotHasKey('filename', $row->metadata ?? []);
    }

    public function test_cancel_marks_job_failed_with_cancelled_code_and_removes_artifacts(): void
    {
        $job = $this->makeJob();
        ProcessExcelJob::dispatchSync($job->uuid);
        $job->refresh();

        /** @var ExcelStorage $storage */
        $storage = app(ExcelStorage::class);
        $previewAbs = $storage->resolveExisting((string) $job->preview_path, ExcelStorage::KIND_PREVIEW);
        $referenceAbs = $storage->resolveExisting((string) $job->reference_path, ExcelStorage::KIND_REFERENCE);
        $this->assertNotNull($previewAbs);
        $this->assertNotNull($referenceAbs);

        app(ExcelJobService::class)->markCancelled($job->fresh(), $job->user);
        $job->refresh();

        $this->assertSame(ExcelJob::STATE_FAILED, $job->state);
        $this->assertSame('cancelled', $job->failure_code);
        $this->assertNull($job->preview_path);
        $this->assertNull($job->reference_path);
        $this->assertFileDoesNotExist($previewAbs);
        $this->assertFileDoesNotExist($referenceAbs);
    }

    public function test_pruner_expires_stale_awaiting_confirm_job(): void
    {
        $job = $this->makeJob();
        ProcessExcelJob::dispatchSync($job->uuid);
        $job->refresh();

        // Backdate the preview window so the pruner trips.
        $job->forceFill(['preview_expires_at' => Carbon::now()->subMinutes(5)])->save();

        $this->artisan('excel-lab:prune')->assertSuccessful();
        $job->refresh();

        $this->assertSame(ExcelJob::STATE_FAILED, $job->state);
        $this->assertSame('preview_expired', $job->failure_code);
        $this->assertNotNull($job->preview_expired_at);

        $this->assertSame(
            1,
            AuditEvent::where('action', ExcelAuditActions::JOB_PREVIEW_EXPIRED)
                ->where('metadata->job_uuid', $job->uuid)
                ->count(),
        );
    }

    public function test_confirm_then_finalize_reaches_ready_with_output(): void
    {
        $job = $this->makeJob();
        ProcessExcelJob::dispatchSync($job->uuid);
        $job->refresh();
        $this->assertSame(ExcelJob::STATE_AWAITING_CONFIRM, $job->state);

        // The controller would record confirm + dispatch FinalizeExcelJob.
        // We exercise the same shape directly in this test.
        app(ExcelJobService::class)->recordConfirm($job, $job->user);
        FinalizeExcelJob::dispatchSync($job->uuid);
        $job->refresh();

        $this->assertSame(ExcelJob::STATE_READY, $job->state);
        $this->assertNotNull($job->output_path);
        $this->assertGreaterThan(0, (int) $job->output_size_bytes);

        // Audit trail covers the preview → confirm → processed handoff.
        $actions = AuditEvent::where('module', 'excel-lab')->orderBy('id')->pluck('action')->all();
        $this->assertContains(ExcelAuditActions::JOB_PREVIEW_READY, $actions);
        $this->assertContains(ExcelAuditActions::JOB_CONFIRMED, $actions);
        $this->assertContains(ExcelAuditActions::JOB_PROCESSED, $actions);
    }

    private function makeJob(): ExcelJob
    {
        $user = User::factory()->create([
            'email' => 'inventory-preview-' . uniqid('', true) . '@example.test',
        ]);

        $reference = $this->buildReferenceWorkbook();
        $input     = $this->buildSyntheticTxt();

        return app(ExcelJobService::class)->create(
            actor: $user,
            formatKey: 'inventory-update-v1',
            sourceTempPath: $input,
            sizeBytes: filesize($input) ?: 0,
            extension: 'txt',
            retainInput: false,
            referenceTempPath: $reference,
            referenceSize: filesize($reference) ?: 0,
            referenceExtension: 'xlsx',
        );
    }

    private function buildReferenceWorkbook(): string
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Inventory');

        $sheet->setCellValue('A' . ColumnMap::HEADER_ROW, 'label');
        $sheet->setCellValue(ColumnMap::letter(ColumnMap::COL_SN)  . ColumnMap::HEADER_ROW, 'SN');
        $sheet->setCellValue(ColumnMap::letter(ColumnMap::COL_KIT) . ColumnMap::HEADER_ROW, 'KIT');
        $sheet->setCellValue(ColumnMap::letter(ColumnMap::COL_UT)  . ColumnMap::HEADER_ROW, 'UT');
        $sheet->setCellValue(ColumnMap::letter(ColumnMap::COL_ACC) . ColumnMap::HEADER_ROW, 'ACC');

        $sheet->setCellValue('A4', 'row-4-label');
        $sheet->setCellValue(ColumnMap::letter(ColumnMap::COL_SN)  . '4', 'SN-AAAA-1');
        $sheet->setCellValue(ColumnMap::letter(ColumnMap::COL_KIT) . '4', 'KIT-AAAA-1');
        $sheet->setCellValue(ColumnMap::letter(ColumnMap::COL_UT)  . '4', 'UT123ABC');
        $sheet->setCellValue(ColumnMap::letter(ColumnMap::COL_ACC) . '4', 'ACC-TEST-001');

        $tempPath = tempnam(sys_get_temp_dir(), 'excellab-ref-') . '.xlsx';
        $writer = IOFactory::createWriter($spreadsheet, 'Xlsx');
        $writer->save($tempPath);
        $spreadsheet->disconnectWorksheets();
        return $tempPath;
    }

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
                  . "شهر 9 - 2025 : 100 GB\n";
        $tempPath = tempnam(sys_get_temp_dir(), 'excellab-input-');
        file_put_contents($tempPath, $contents);
        return $tempPath;
    }
}
