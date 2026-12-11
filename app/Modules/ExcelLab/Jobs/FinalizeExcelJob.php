<?php

declare(strict_types=1);

namespace App\Modules\ExcelLab\Jobs;

use App\Modules\ExcelLab\Models\ExcelJob;
use App\Modules\ExcelLab\Services\ExcelJobService;
use App\Modules\ExcelLab\Services\Storage\ExcelStorage;
use App\Modules\ExcelLab\Services\Workbook\Contracts\WorkbookVerifierContract;
use App\Modules\ExcelLab\Services\Workbook\Contracts\WorkbookWriterContract;
use App\Modules\ExcelLab\Services\Workbook\WritePlan;
use App\Modules\ExcelLab\Services\Workbook\WritePlanInvalidException;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use RuntimeException;
use Throwable;

/**
 * Phase 2 — runs after the user has Confirmed an awaiting_confirm job.
 *
 * Loads the saved plan.json, replays the WritePlan against the
 * (still-on-disk) reference workbook via the WorkbookWriter contract,
 * then verifies via WorkbookVerifier. On success the job moves to
 * `ready` and the preview/reference artifacts are cleaned. On verify
 * failure the output is renamed to *__UNVERIFIED.xlsx and the job
 * moves to `failed`.
 *
 * Process boundary: this class imports neither PhpSpreadsheet nor any
 * concrete reader/writer/verifier — only the contracts and the pure
 * value objects. ProcessingBoundaryTest guards the seam.
 */
final class FinalizeExcelJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    /** Same idempotency / timeout discipline as ProcessExcelJob. */
    public int $tries = 1;
    public int $timeout = 600;

    public function __construct(public readonly string $jobUuid) {}

    public function failed(Throwable $exception): void
    {
        $job = ExcelJob::where('uuid', $this->jobUuid)->first();
        if ($job === null || $job->isTerminal()) {
            return;
        }
        app(ExcelJobService::class)->markFailed($job, 'worker_died');
    }

    public function handle(
        ExcelJobService $jobs,
        ExcelStorage $storage,
        WorkbookWriterContract $writer,
        WorkbookVerifierContract $verifier,
    ): void {
        $job = ExcelJob::where('uuid', $this->jobUuid)->first();
        if ($job === null || $job->state !== ExcelJob::STATE_AWAITING_CONFIRM) {
            return;
        }

        try {
            // Load preview/plan.json
            if ($job->preview_path === null) {
                $jobs->markFailed($job, 'preview_missing');
                return;
            }
            $previewAbsolute = $storage->resolveExisting(
                (string) $job->preview_path,
                ExcelStorage::KIND_PREVIEW,
            );
            if ($previewAbsolute === null) {
                $jobs->markFailed($job, 'preview_missing');
                return;
            }
            $payload = json_decode((string) @file_get_contents($previewAbsolute), true);
            if (!is_array($payload) || !isset($payload['write_plan']['entries'], $payload['write_plan']['sheet'])) {
                $jobs->markFailed($job, 'preview_corrupt');
                return;
            }
            $writePlan = new WritePlan(
                sheetName: (string) $payload['write_plan']['sheet'],
                entries: (array) $payload['write_plan']['entries'],
            );
            try {
                WritePlan::assertWellFormed($writePlan);
            } catch (WritePlanInvalidException) {
                $jobs->markFailed($job, 'preview_corrupt');
                return;
            }

            // Reference workbook still on disk.
            if ($job->reference_path === null) {
                $jobs->markFailed($job, 'reference_missing');
                return;
            }
            $absoluteReference = $storage->resolveExisting(
                (string) $job->reference_path,
                ExcelStorage::KIND_REFERENCE,
            );
            if ($absoluteReference === null) {
                $jobs->markFailed($job, 'reference_missing');
                return;
            }

            // writing → verifying → ready
            $jobs->transition($job, ExcelJob::STATE_WRITING);
            $outputRelative = $this->prepareOutputPath($storage, $job->uuid);
            $outputAbsolute = storage_path('app/private/' . $outputRelative);
            $writer->write($absoluteReference, $writePlan, $outputAbsolute);

            $jobs->transition($job, ExcelJob::STATE_VERIFYING);
            $mismatches = $verifier->verify($outputAbsolute, $writePlan);
            if ($mismatches !== []) {
                $unverifiedRelative = preg_replace('/\.xlsx$/', '__UNVERIFIED.xlsx', $outputRelative) ?? $outputRelative;
                $unverifiedAbsolute = storage_path('app/private/' . $unverifiedRelative);
                @rename($outputAbsolute, $unverifiedAbsolute);
                $jobs->markVerifyFailed(
                    $job,
                    count($mismatches),
                    @filesize($unverifiedAbsolute) ?: null,
                    $unverifiedRelative,
                );
                return;
            }

            $outputSize = @filesize($outputAbsolute) ?: null;

            // Preserve counts from the matching pass — the JSON already
            // reflects them via the outcomes table, but markProcessed
            // expects a counts array. Recompute from outcomes for honesty.
            $counts = $this->countOutcomes($job);
            $jobs->markProcessed($job, $outputRelative, $outputSize, $counts);
        } catch (Throwable $e) {
            $jobs->markFailed($job, 'finalize_exception');
            throw $e;
        }
    }

    private function prepareOutputPath(ExcelStorage $storage, string $uuid): string
    {
        $outputDirRelative = $storage->jobDirectoryRelative($uuid, ExcelStorage::KIND_OUTPUT);
        if ($outputDirRelative === null) {
            throw new RuntimeException('output_path_invalid');
        }
        $outputDirAbsolute = storage_path('app/private/' . $outputDirRelative);
        if (!is_dir($outputDirAbsolute)) {
            mkdir($outputDirAbsolute, 0700, true);
        }
        return $outputDirRelative . '/output.xlsx';
    }

    /**
     * @return array<string, int>
     */
    private function countOutcomes(ExcelJob $job): array
    {
        $rows = $job->outcomes()->get();
        return [
            'parsed'    => $rows->count(),
            'matched'   => $rows->where('status', 'matched')->count(),
            'ambiguous' => $rows->where('status', 'ambiguous')->count(),
            'conflict'  => $rows->where('status', 'conflict')->count(),
            'error'     => $rows->where('status', 'error')->count(),
        ];
    }
}
