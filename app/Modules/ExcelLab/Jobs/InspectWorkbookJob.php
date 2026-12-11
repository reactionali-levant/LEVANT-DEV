<?php

declare(strict_types=1);

namespace App\Modules\ExcelLab\Jobs;

use App\Modules\ExcelLab\Models\ExcelJob;
use App\Modules\ExcelLab\Services\ExcelJobService;
use App\Modules\ExcelLab\Services\InspectionService;
use App\Modules\ExcelLab\Services\Storage\ExcelStorage;
use App\Modules\ExcelLab\Services\Workbook\Contracts\WorkbookInspectorContract;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

/**
 * Read-only inspection runner.
 *
 *   queued → parsing → ready
 *
 * Distinct from ProcessExcelJob: no match, no plan, no write, no
 * verify. The pipeline is "open file → call WorkbookInspector →
 * persist report → mark ready".
 *
 * Same idempotency / timeout / failed() discipline as the other jobs.
 * Process boundary stays guarded — this class imports neither
 * PhpSpreadsheet nor any concrete implementation, only the contract.
 */
final class InspectWorkbookJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 1;
    public int $timeout = 600;

    public function __construct(public readonly string $jobUuid) {}

    public function handle(
        ExcelJobService $jobs,
        InspectionService $inspection,
        WorkbookInspectorContract $inspector,
        ExcelStorage $storage,
    ): void {
        $job = ExcelJob::where('uuid', $this->jobUuid)->first();
        if ($job === null || $job->state !== ExcelJob::STATE_QUEUED) {
            return;
        }

        try {
            $jobs->markStarted($job);

            $absoluteInput = $storage->resolveExisting(
                (string) $job->input_path,
                ExcelStorage::KIND_INPUT,
            );
            if ($absoluteInput === null) {
                $jobs->markFailed($job, 'input_missing');
                return;
            }

            $report = $inspector->inspect($absoluteInput);

            $inspection->persistReport($job->fresh() ?? $job, $report);

            // Inspection inputs are deleted after processing unless
            // the user explicitly opted into retention — same policy
            // as inventory-update.
            $job->refresh();
            if ($job->input_retain_until === null || !$job->input_retain_until->isFuture()) {
                if ($job->input_path !== null) {
                    $abs = $storage->resolveExisting($job->input_path, ExcelStorage::KIND_INPUT);
                    if ($abs !== null) {
                        @unlink($abs);
                    }
                    $job->forceFill([
                        'input_path'       => null,
                        'input_deleted_at' => now(),
                    ])->save();
                }
            }
        } catch (Throwable $e) {
            $jobs->markFailed($job, 'inspect_exception');
            throw $e;
        }
    }

    public function failed(Throwable $exception): void
    {
        $job = ExcelJob::where('uuid', $this->jobUuid)->first();
        if ($job === null || $job->isTerminal()) {
            return;
        }
        app(ExcelJobService::class)->markFailed($job, 'worker_died');
    }
}
