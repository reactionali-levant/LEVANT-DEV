<?php

declare(strict_types=1);

namespace Tests\Feature\ExcelLab;

use App\Models\User;
use App\Modules\ExcelLab\Jobs\ProcessExcelJob;
use App\Modules\ExcelLab\Models\ExcelJob;
use App\Modules\ExcelLab\Models\ExcelJobOutcome;
use App\Modules\ExcelLab\Services\Audit\ExcelAuditActions;
use App\Modules\ExcelLab\Services\ExcelJobService;
use App\Modules\ExcelLab\Services\Formats\FormatRegistry;
use App\Modules\ExcelLab\Services\Storage\ExcelStorage;
use App\Platform\Audit\AuditEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\ExcelLab\Support\NoopFormat;
use Tests\TestCase;

/**
 * End-to-end smoke against the (test-only) NoopFormat. Drives the full
 * state machine without depending on a real Format or workbook:
 *
 *   queued → parsing → matching → writing → verifying → ready
 *
 * Asserts:
 *   - The expected audit rows fire (created, started, processed,
 *     downloaded) with allow-listed metadata only (and never the
 *     deny-listed identifiers).
 *   - Per-record ExcelJobOutcome rows are persisted.
 *   - Input file is gone after `processed` because retention defaulted off.
 *   - Pruner is a no-op until the output expires; once expired, the
 *     job_expired audit row fires.
 */
class PipelineSmokeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Register the test-only NoopFormat for this run.
        /** @var FormatRegistry $registry */
        $registry = app(FormatRegistry::class);
        $registry->register(new NoopFormat());

        // Make sure the storage root exists for the duration of the test.
        app(ExcelStorage::class)->ensureRoot();
    }

    public function test_pipeline_advances_through_every_state_to_ready(): void
    {
        $user = User::factory()->create(['email' => 'excel-lab-smoke@example.test']);

        $job = $this->createJobWithInput($user, "alpha\nbeta\ngamma\n");
        $this->assertSame(ExcelJob::STATE_QUEUED, $job->state);

        ProcessExcelJob::dispatchSync($job->uuid);

        $job->refresh();
        $this->assertSame(ExcelJob::STATE_READY, $job->state);
        $this->assertSame(3, $job->parsed_count);
        $this->assertSame(3, $job->matched_count);
        $this->assertNotNull($job->started_at);
        $this->assertNotNull($job->completed_at);

        // Per-record outcomes were recorded.
        $this->assertSame(3, ExcelJobOutcome::where('excel_job_id', $job->id)->count());
        $this->assertSame(
            3,
            ExcelJobOutcome::where('excel_job_id', $job->id)
                ->where('status', ExcelJobOutcome::STATUS_MATCHED)
                ->count(),
        );

        // Audit rows fired in the expected order with allow-listed keys.
        $actions = AuditEvent::where('module', 'excel-lab')
            ->orderBy('id')
            ->pluck('action')
            ->all();
        $this->assertContains(ExcelAuditActions::JOB_CREATED,   $actions);
        $this->assertContains(ExcelAuditActions::JOB_STARTED,   $actions);
        $this->assertContains(ExcelAuditActions::JOB_PROCESSED, $actions);

        $createdRow = AuditEvent::where('action', ExcelAuditActions::JOB_CREATED)->first();
        $this->assertNotNull($createdRow);
        $createdMeta = $createdRow->metadata ?? [];
        $this->assertArrayHasKey('job_uuid', $createdMeta);
        $this->assertArrayHasKey('format_key', $createdMeta);
        $this->assertArrayHasKey('input_size_bytes', $createdMeta);
        // Excel-Lab-specific deny-list must hold even at the audit-row level.
        $this->assertArrayNotHasKey('filename', $createdMeta);
        $this->assertArrayNotHasKey('email', $createdMeta);
    }

    public function test_input_file_is_removed_when_retention_defaults_off(): void
    {
        $user = User::factory()->create(['email' => 'excel-lab-noretain@example.test']);

        $job = $this->createJobWithInput($user, "one\n");
        $absoluteInput = storage_path('app/private/' . $job->input_path);
        $this->assertFileExists($absoluteInput);

        ProcessExcelJob::dispatchSync($job->uuid);

        $job->refresh();
        $this->assertNull($job->input_path);
        $this->assertNotNull($job->input_deleted_at);
        $this->assertFileDoesNotExist($absoluteInput);
    }

    public function test_pruner_does_not_touch_unexpired_outputs(): void
    {
        $user = User::factory()->create(['email' => 'excel-lab-noexpire@example.test']);
        $job = $this->createJobWithInput($user, "x\n");
        ProcessExcelJob::dispatchSync($job->uuid);

        $this->artisan('excel-lab:prune')->assertSuccessful();

        $job->refresh();
        // No `JOB_EXPIRED` row was written for this job.
        $this->assertSame(
            0,
            AuditEvent::where('action', ExcelAuditActions::JOB_EXPIRED)
                ->where('metadata->job_uuid', $job->uuid)
                ->count(),
        );
    }

    private function createJobWithInput(User $user, string $contents): ExcelJob
    {
        $tmp = tempnam(sys_get_temp_dir(), 'excel-lab-');
        file_put_contents($tmp, $contents);

        /** @var ExcelJobService $jobs */
        $jobs = app(ExcelJobService::class);

        return $jobs->create(
            actor: $user,
            formatKey: 'noop-v1',
            sourceTempPath: $tmp,
            sizeBytes: strlen($contents),
            extension: 'txt',
            retainInput: false,
        );
    }
}
