<?php

declare(strict_types=1);

namespace App\Modules\ExcelLab\Jobs;

use App\Modules\ExcelLab\Models\ExcelJob;
use App\Modules\ExcelLab\Services\ExcelJobService;
use App\Modules\ExcelLab\Services\Formats\FormatRegistry;
use App\Modules\ExcelLab\Services\Storage\ExcelStorage;
use App\Modules\ExcelLab\Services\Workbook\Contracts\WorkbookReaderContract;
use App\Modules\ExcelLab\Services\Workbook\Contracts\WorkbookVerifierContract;
use App\Modules\ExcelLab\Services\Workbook\Contracts\WorkbookWriterContract;
use App\Modules\ExcelLab\Services\Workbook\DiffPlanComputer;
use App\Modules\ExcelLab\Services\Workbook\WritePlan;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use RuntimeException;
use Throwable;

/**
 * Drives a fresh ExcelJob through:
 *
 *   queued → parsing → matching → (preview branch | direct write branch)
 *
 *   preview branch (Format::requiresPreview() = true):
 *      → previewing → awaiting_confirm    [STOP — user confirms via HTTP]
 *
 *   direct write branch (Format::requiresPreview() = false):
 *      → writing → verifying → ready
 *
 * The post-confirm path lives in FinalizeExcelJob (separate job class
 * so the queue can retry the cell writes independently of parse/match).
 *
 * Process boundary: this class imports neither PhpSpreadsheet nor any
 * concrete reader/writer/verifier — only the contracts and the pure
 * value objects. ProcessingBoundaryTest guards the seam.
 */
final class ProcessExcelJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    /**
     * Excel processing is not idempotent — partial writes from a
     * second attempt would corrupt the output and the audit trail.
     * Run once; if it fails, surface the failure and stop.
     */
    public int $tries = 1;

    /**
     * 10 minutes is well above the 90s perf budget we test against.
     * If a job takes longer the queue worker SIGALRMs it and Laravel
     * routes through ::failed() so the row is marked failed instead
     * of stuck in `parsing`.
     */
    public int $timeout = 600;

    public function __construct(public readonly string $jobUuid) {}

    /**
     * Last-resort handler — Laravel calls this when handle() fails
     * AND tries are exhausted (we set tries=1, so this fires on the
     * first failure). Critically, also fires on timeout / OOM /
     * supervisor kill, paths where handle() never gets to call
     * markFailed() inline. This makes those paths recoverable.
     */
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
        FormatRegistry $formats,
        ExcelStorage $storage,
        WorkbookReaderContract $reader,
        WorkbookWriterContract $writer,
        WorkbookVerifierContract $verifier,
        DiffPlanComputer $diffComputer,
    ): void {
        $job = ExcelJob::where('uuid', $this->jobUuid)->first();
        if ($job === null || $job->state !== ExcelJob::STATE_QUEUED) {
            return;
        }

        $referenceOpened = false;

        try {
            $jobs->markStarted($job);

            $format = $formats->get($job->format_key);

            $absoluteInput = $storage->resolveExisting(
                (string) $job->input_path,
                ExcelStorage::KIND_INPUT,
            );
            if ($absoluteInput === null) {
                $jobs->markFailed($job, 'input_missing');
                return;
            }

            $parseResult = $format->parse($absoluteInput);

            $referenceReader = null;
            $absoluteReference = null;
            if ($format->needsReferenceWorkbook()) {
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
                $reader->open($absoluteReference);
                $referenceOpened = true;
                $referenceReader = $reader;
            }

            $jobs->transition($job, ExcelJob::STATE_MATCHING);
            $report = $format->match($parseResult, $referenceReader);

            foreach ($report->verdicts as $recordIndex => $status) {
                $detail = $report->details[$recordIndex] ?? null;
                $jobs->recordOutcome($job, (int) $recordIndex, (string) $status, $detail);
            }

            $writePlan = $format->plan($parseResult, $report, $referenceReader);

            // -- Preview branch -----------------------------------------------
            if ($format->requiresPreview()) {
                if ($writePlan === null) {
                    // Nothing to write → there is nothing to preview;
                    // mark the job processed with an empty output and
                    // an honest matched/unmatched count summary.
                    $jobs->transition($job, ExcelJob::STATE_VERIFYING);
                    $jobs->markProcessed($job, null, null, $this->countSummary($parseResult, $report));
                    return;
                }
                $jobs->transition($job, ExcelJob::STATE_PREVIEWING);

                if ($referenceReader === null) {
                    throw new RuntimeException('preview_without_reference');
                }
                $diffPlan = $diffComputer->compute($writePlan, $referenceReader);

                $previewRelative = $this->writePreviewJson($storage, $job, $writePlan, $diffPlan, $format->key(), $format->version());

                $jobs->markAwaitingConfirm(
                    $job,
                    $previewRelative,
                    $diffPlan->changedCount,
                    $diffPlan->unchangedCount,
                    $writePlan->supersededCount,
                    $this->countSummary($parseResult, $report),
                );
                return;
            }

            // -- Direct-write branch ----------------------------------------
            $jobs->transition($job, ExcelJob::STATE_WRITING);
            $outputRelative = null;
            $outputSize = null;

            if ($writePlan !== null) {
                if ($absoluteReference === null) {
                    throw new RuntimeException('write_without_reference');
                }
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
            } else {
                $jobs->transition($job, ExcelJob::STATE_VERIFYING);
            }

            $jobs->markProcessed($job, $outputRelative, $outputSize, $this->countSummary($parseResult, $report));
        } catch (Throwable $e) {
            $jobs->markFailed($job, 'processing_exception');
            throw $e;
        } finally {
            if ($referenceOpened) {
                try { $reader->close(); } catch (\Throwable) {}
            }
        }
    }

    /**
     * @return array<string, int>
     */
    private function countSummary(\App\Modules\ExcelLab\Services\Formats\ParseResult $parsed, \App\Modules\ExcelLab\Services\Formats\ValidationReport $report): array
    {
        return [
            'parsed'    => $parsed->recordCount(),
            'matched'   => $report->countOf('matched'),
            'ambiguous' => $report->countOf('ambiguous'),
            'conflict'  => $report->countOf('conflict'),
            'error'     => $report->countOf('error'),
        ];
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

    private function writePreviewJson(
        ExcelStorage $storage,
        ExcelJob $job,
        WritePlan $writePlan,
        \App\Modules\ExcelLab\Services\Workbook\DiffPlan $diffPlan,
        string $formatKey,
        string $formatVersion,
    ): string {
        $previewDirRelative = $storage->jobDirectoryRelative($job->uuid, ExcelStorage::KIND_PREVIEW);
        if ($previewDirRelative === null) {
            throw new RuntimeException('preview_path_invalid');
        }
        $previewDirAbsolute = storage_path('app/private/' . $previewDirRelative);
        if (!is_dir($previewDirAbsolute)) {
            mkdir($previewDirAbsolute, 0700, true);
        }
        $relative = $previewDirRelative . '/plan.json';
        $absolute = storage_path('app/private/' . $relative);

        $payload = [
            'version'         => 1,
            'format_key'      => $formatKey,
            'format_version'  => $formatVersion,
            'write_plan'      => [
                'sheet'   => $writePlan->sheetName,
                'entries' => $writePlan->entries,
            ],
            'diff_plan'       => [
                'sheet'           => $diffPlan->sheetName,
                'entries'         => $diffPlan->entries,
                'changed_count'   => $diffPlan->changedCount,
                'unchanged_count' => $diffPlan->unchangedCount,
            ],
        ];

        $tempPath = $absolute . '.tmp.' . bin2hex(random_bytes(8));
        if (file_put_contents($tempPath, json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)) === false) {
            throw new RuntimeException('preview_write_failed');
        }
        @chmod($tempPath, 0600);
        if (!@rename($tempPath, $absolute)) {
            @unlink($tempPath);
            throw new RuntimeException('preview_atomic_rename_failed');
        }
        return $relative;
    }
}
