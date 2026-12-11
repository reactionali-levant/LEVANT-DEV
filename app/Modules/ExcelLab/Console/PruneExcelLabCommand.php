<?php

declare(strict_types=1);

namespace App\Modules\ExcelLab\Console;

use App\Modules\ExcelLab\Models\ExcelJob;
use App\Modules\ExcelLab\Services\Audit\ExcelAuditActions;
use App\Modules\ExcelLab\Services\Audit\ExcelAuditMetadata;
use App\Modules\ExcelLab\Services\ExcelJobService;
use App\Modules\ExcelLab\Services\Storage\ExcelStorage;
use App\Platform\Audit\AuditLogger;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;

/**
 * Hourly cleanup of expired Excel Lab artifacts.
 *
 * Behaviour (in order):
 *   1. Awaiting_confirm jobs whose preview_expires_at has passed →
 *      flipped to failed/preview_expired via ExcelJobService, plan +
 *      reference unlinked.
 *   2. Output, unverified output, preview JSON, AND report JSON files
 *      past their TTL → unlinked, output_expired_at stamped, audit row
 *      emitted (`excel-lab.job.expired`).
 *   3. Retained input files past their retention window → unlinked,
 *      input_path nulled, audit row emitted (`excel-lab.job.input_pruned`).
 *   4. Job rows older than `job_row_retention_days` → cascade-deleted
 *      (drops outcomes + audit metadata that lives elsewhere is
 *      preserved by audit_events).
 *   5. Orphaned per-job directories with no DB row → unlinked, audit
 *      row emitted (`excel-lab.job.orphan_pruned`).
 *
 * Belt-and-braces: every unlink goes through ExcelStorage path validation,
 * so a corrupted DB row pointing outside the allow-listed root cannot
 * cause damage outside `storage/app/private/excel-lab/`.
 */
final class PruneExcelLabCommand extends Command
{
    protected $signature = 'excel-lab:prune';

    protected $description = 'Remove expired Excel Lab outputs, retained inputs, old job rows, and orphaned directories.';

    public function __construct(
        private readonly ExcelStorage $storage,
        private readonly AuditLogger $audit,
        private readonly ExcelJobService $jobs,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        // Excel Lab is suspended unless EXCEL_LAB_ENABLED, and its migrations
        // are unmounted with it, so a server that never ran them has no job
        // table — and this hourly run failed on every call there. Where the
        // table exists, the module ran before it was suspended and the cleanup
        // still runs: expired uploads must not outlive the suspension.
        if (! Schema::hasTable((new ExcelJob)->getTable())) {
            $this->info('Excel Lab has no job table on this server; nothing to prune.');

            return self::SUCCESS;
        }

        $now = Carbon::now();

        $this->expireAwaitingConfirmJobs($now);
        $this->expireOutputs($now);
        $this->expireRetainedInputs($now);
        $this->deleteOldJobRows($now);
        $this->sweepOrphanDirectories();

        return self::SUCCESS;
    }

    /**
     * Phase 2 — awaiting_confirm jobs whose preview window has elapsed
     * are flipped to `failed/preview_expired` and their plan + reference
     * artifacts are removed via ExcelJobService.
     */
    private function expireAwaitingConfirmJobs(Carbon $now): void
    {
        ExcelJob::query()
            ->where('state', ExcelJob::STATE_AWAITING_CONFIRM)
            ->whereNotNull('preview_expires_at')
            ->where('preview_expires_at', '<', $now)
            ->each(function (ExcelJob $job): void {
                $this->jobs->markPreviewExpired($job);
            });
    }

    private function expireOutputs(Carbon $now): void
    {
        ExcelJob::query()
            ->whereNotNull('output_expires_at')
            ->whereNull('output_expired_at')
            ->where('output_expires_at', '<', $now)
            ->each(function (ExcelJob $job) use ($now): void {
                $bytesFreed = 0;
                $artifacts = [
                    [$job->output_path,             ExcelStorage::KIND_OUTPUT],
                    [$job->unverified_output_path,  ExcelStorage::KIND_OUTPUT],
                    [$job->preview_path,            ExcelStorage::KIND_PREVIEW],
                    [$job->report_path,             ExcelStorage::KIND_REPORT],
                ];
                foreach ($artifacts as [$relative, $kind]) {
                    if ($relative === null) {
                        continue;
                    }
                    $absolute = $this->storage->resolveExisting($relative, $kind);
                    if ($absolute !== null) {
                        $bytesFreed += @filesize($absolute) ?: 0;
                        @unlink($absolute);
                    }
                }
                $job->forceFill([
                    'output_path'             => null,
                    'unverified_output_path'  => null,
                    'preview_path'            => null,
                    'report_path'             => null,
                    'output_expired_at'       => $now,
                ])->save();

                $this->audit->success(ExcelAuditActions::MODULE, ExcelAuditActions::JOB_EXPIRED, $job->user,
                    ExcelAuditMetadata::sanitize([
                        'job_uuid'    => $job->uuid,
                        'bytes_freed' => $bytesFreed,
                    ]),
                );
            });
    }

    private function expireRetainedInputs(Carbon $now): void
    {
        ExcelJob::query()
            ->whereNotNull('input_path')
            ->whereNotNull('input_retain_until')
            ->where('input_retain_until', '<', $now)
            ->each(function (ExcelJob $job) use ($now): void {
                $absolute = $this->storage->resolveExisting(
                    (string) $job->input_path,
                    ExcelStorage::KIND_INPUT,
                );
                $bytesFreed = 0;
                if ($absolute !== null) {
                    $bytesFreed = @filesize($absolute) ?: 0;
                    @unlink($absolute);
                }
                $job->forceFill([
                    'input_path'       => null,
                    'input_deleted_at' => $now,
                ])->save();

                $this->audit->success(ExcelAuditActions::MODULE, ExcelAuditActions::JOB_INPUT_PRUNED, $job->user,
                    ExcelAuditMetadata::sanitize([
                        'job_uuid'    => $job->uuid,
                        'bytes_freed' => $bytesFreed,
                    ]),
                );
            });
    }

    private function deleteOldJobRows(Carbon $now): void
    {
        $days = (int) config('excel_lab.retention.job_row_retention_days', 30);
        $cutoff = $now->copy()->subDays($days);
        ExcelJob::query()
            ->where('created_at', '<', $cutoff)
            ->delete();
    }

    private function sweepOrphanDirectories(): void
    {
        $root = $this->storage->rootRealpath();
        if ($root === null) {
            return;
        }
        $entries = @scandir($root) ?: [];
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            if (!$this->storage->validateUuid($entry)) {
                continue;
            }
            $hasJob = ExcelJob::where('uuid', $entry)->exists();
            if ($hasJob) {
                continue;
            }
            $directory = $root . DIRECTORY_SEPARATOR . $entry;
            $resolvedDir = realpath($directory);
            if ($resolvedDir === false) {
                continue;
            }
            // Belt-and-braces: never delete anything outside the allow-listed root.
            if (!str_starts_with($resolvedDir, $root . DIRECTORY_SEPARATOR)) {
                continue;
            }
            $bytesFreed = $this->removeDirectoryRecursively($resolvedDir);
            $this->audit->success(ExcelAuditActions::MODULE, ExcelAuditActions::JOB_ORPHAN_PRUNED, null,
                ExcelAuditMetadata::sanitize([
                    'job_uuid'    => $entry,
                    'bytes_freed' => $bytesFreed,
                ]),
            );
        }
    }

    private function removeDirectoryRecursively(string $directory): int
    {
        $bytesFreed = 0;
        $entries = @scandir($directory) ?: [];
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $directory . DIRECTORY_SEPARATOR . $entry;
            if (is_dir($path) && !is_link($path)) {
                $bytesFreed += $this->removeDirectoryRecursively($path);
            } else {
                $bytesFreed += @filesize($path) ?: 0;
                @unlink($path);
            }
        }
        @rmdir($directory);
        return $bytesFreed;
    }
}
