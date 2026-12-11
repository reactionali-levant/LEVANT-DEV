<?php

declare(strict_types=1);

namespace Tests\Feature\ExcelLab;

use App\Models\User;
use App\Modules\ExcelLab\Jobs\FinalizeExcelJob;
use App\Modules\ExcelLab\Jobs\ProcessExcelJob;
use App\Modules\ExcelLab\Models\ExcelJob;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

/**
 * If the queue worker dies mid-job (timeout / OOM / supervisor kill),
 * the job's handle() never gets to call markFailed(). Laravel routes
 * those terminations through ::failed(), and our hook MUST mark the
 * corresponding excel_jobs row as failed/worker_died — otherwise
 * non-terminal rows pile up forever.
 *
 * These tests synthesize the worker-death path by invoking ::failed()
 * directly with a synthetic exception.
 */
class WorkerDeathRecoveryTest extends TestCase
{
    use RefreshDatabase;

    public function test_process_failed_marks_non_terminal_job_worker_died(): void
    {
        $job = $this->makeJob(ExcelJob::STATE_PARSING);

        (new ProcessExcelJob($job->uuid))->failed(new RuntimeException('synthetic'));

        $job->refresh();
        $this->assertSame(ExcelJob::STATE_FAILED, $job->state);
        $this->assertSame('worker_died', $job->failure_code);
    }

    public function test_finalize_failed_marks_non_terminal_job_worker_died(): void
    {
        $job = $this->makeJob(ExcelJob::STATE_AWAITING_CONFIRM);

        (new FinalizeExcelJob($job->uuid))->failed(new RuntimeException('synthetic'));

        $job->refresh();
        $this->assertSame(ExcelJob::STATE_FAILED, $job->state);
        $this->assertSame('worker_died', $job->failure_code);
    }

    public function test_already_terminal_jobs_are_not_overwritten(): void
    {
        $job = $this->makeJob(ExcelJob::STATE_READY);

        (new ProcessExcelJob($job->uuid))->failed(new RuntimeException('synthetic'));

        $job->refresh();
        $this->assertSame(ExcelJob::STATE_READY, $job->state, 'failed() must not flip a terminal job');
        $this->assertNull($job->failure_code);
    }

    public function test_unknown_job_uuid_is_a_no_op(): void
    {
        (new ProcessExcelJob('99999999-9999-9999-9999-999999999999'))->failed(new RuntimeException('synthetic'));
        // Pure assertion that no exception bubbled out.
        $this->assertTrue(true);
    }

    private function makeJob(string $state): ExcelJob
    {
        $user = User::factory()->create([
            'email' => 'worker-died-' . uniqid('', true) . '@example.test',
        ]);
        $job = new ExcelJob();
        $job->forceFill([
            'uuid'                => '33333333-3333-3333-3333-3333' . sprintf('%08d', random_int(0, 99999999)),
            'user_id'             => $user->getKey(),
            'format_key'          => 'inventory-update-v1',
            'format_version'      => '1',
            'state'               => $state,
            'input_filename_hash' => str_repeat('a', 64),
            'input_size_bytes'    => 0,
            'input_extension'     => 'txt',
        ])->save();
        return $job->fresh() ?? $job;
    }
}
