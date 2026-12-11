<?php

declare(strict_types=1);

namespace App\Modules\ExcelLab\Services;

use App\Models\User;
use App\Modules\ExcelLab\Models\ExcelJob;
use App\Modules\ExcelLab\Models\ExcelJobOutcome;
use App\Modules\ExcelLab\Services\Audit\ExcelAuditActions;
use App\Modules\ExcelLab\Services\Audit\ExcelAuditMetadata;
use App\Modules\ExcelLab\Services\Formats\FormatContract;
use App\Modules\ExcelLab\Services\Formats\FormatRegistry;
use App\Modules\ExcelLab\Services\Storage\ExcelStorage;
use App\Platform\Audit\AuditLogger;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Excel Lab orchestrator. Owns:
 *   - job creation (UUID, initial state, input record-keeping),
 *   - state-machine transitions (queued → parsing → … → ready/failed),
 *   - layered authorization (controller middleware + service-layer check),
 *   - finalization (output expiry, input retention/deletion),
 *   - audit-row emission with module-side metadata redaction.
 *
 * Controllers and the queue job both go through this service; nothing
 * else writes to ExcelJob directly. State-bearing fields live OUT of
 * $fillable on the model and are mutated here via forceFill().
 *
 * Layered authz: the middleware stack already enforces auth tier; this
 * service additionally checks ownership inside assertCanView() /
 * assertCanDownload(). Foreign jobs return 404 to avoid leaking
 * existence to non-owners; admin can always reach across, but each
 * cross-user touch fires an audit row.
 */
final class ExcelJobService
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly FormatRegistry $formats,
        private readonly ExcelStorage $storage,
    ) {}

    public function create(
        User $actor,
        string $formatKey,
        string $sourceTempPath,
        int $sizeBytes,
        string $extension,
        bool $retainInput,
        ?string $referenceTempPath = null,
        ?int $referenceSize = null,
        ?string $referenceExtension = null,
    ): ExcelJob {
        $format = $this->resolveFormat($formatKey, $actor);

        $uuid = (string) Str::uuid();
        $relativeInputDir = $this->storage->jobDirectoryRelative($uuid, ExcelStorage::KIND_INPUT);
        if ($relativeInputDir === null) {
            throw new RuntimeException('storage_init_failed');
        }
        $absoluteInputDir = storage_path('app/private/' . $relativeInputDir);
        if (!is_dir($absoluteInputDir)) {
            mkdir($absoluteInputDir, 0700, true);
        }

        $relativeInputFile = $relativeInputDir . '/source.' . strtolower($extension);
        $absoluteInputFile = storage_path('app/private/' . $relativeInputFile);

        if (!@rename($sourceTempPath, $absoluteInputFile)) {
            // Fallback: copy-then-unlink (rename across volumes can fail).
            if (!@copy($sourceTempPath, $absoluteInputFile)) {
                throw new RuntimeException('input_persist_failed');
            }
            @unlink($sourceTempPath);
        }
        @chmod($absoluteInputFile, 0600);

        $hash = hash_file('sha256', $absoluteInputFile) ?: '';

        $retainHours = (int) config('excel_lab.retention.input_retention_hours', 24);

        $referenceMeta = null;
        if ($format->needsReferenceWorkbook()) {
            if ($referenceTempPath === null || $referenceSize === null || $referenceExtension === null) {
                throw new RuntimeException('reference_required');
            }
            $referenceMeta = $this->persistReference(
                $uuid, $referenceTempPath, $referenceSize, $referenceExtension,
            );
        }

        $job = DB::transaction(function () use (
            $actor, $format, $uuid, $relativeInputFile, $sizeBytes, $extension, $hash, $retainInput, $retainHours, $referenceMeta,
        ) {
            $attrs = [
                'uuid'                => $uuid,
                'user_id'             => $actor->getKey(),
                'format_key'          => $format->key(),
                'format_version'      => $format->version(),
                'input_filename_hash' => $hash,
                'input_size_bytes'    => $sizeBytes,
                'input_extension'     => strtolower($extension),
                'input_path'          => $relativeInputFile,
                'input_retain_until'  => $retainInput ? Carbon::now()->addHours($retainHours) : null,
            ];
            if ($referenceMeta !== null) {
                $attrs += [
                    'reference_filename_hash' => $referenceMeta['hash'],
                    'reference_size_bytes'    => $referenceMeta['size'],
                    'reference_extension'     => $referenceMeta['extension'],
                    'reference_path'          => $referenceMeta['path'],
                ];
            }
            $row = ExcelJob::create($attrs);
            $row->forceFill(['state' => ExcelJob::STATE_QUEUED])->save();
            return $row;
        });

        $this->audit->success(ExcelAuditActions::MODULE, ExcelAuditActions::JOB_CREATED, $actor,
            ExcelAuditMetadata::sanitize([
                'job_uuid'               => $uuid,
                'format_key'             => $format->key(),
                'format_version'         => $format->version(),
                'input_size_bytes'       => $sizeBytes,
                'input_extension'        => strtolower($extension),
                'input_sha256_short'     => substr($hash, 0, 16),
                'reference_size_bytes'   => $referenceMeta['size']            ?? null,
                'reference_sha256_short' => isset($referenceMeta['hash']) ? substr($referenceMeta['hash'], 0, 16) : null,
                'retain_input'           => $retainInput,
            ]),
        );

        return $job->fresh() ?? $job;
    }

    /**
     * @return array{hash:string, size:int, extension:string, path:string}
     */
    private function persistReference(string $uuid, string $sourceTempPath, int $sizeBytes, string $extension): array
    {
        $relativeRefDir = $this->storage->jobDirectoryRelative($uuid, ExcelStorage::KIND_REFERENCE);
        if ($relativeRefDir === null) {
            throw new RuntimeException('storage_init_failed');
        }
        $absoluteRefDir = storage_path('app/private/' . $relativeRefDir);
        if (!is_dir($absoluteRefDir)) {
            mkdir($absoluteRefDir, 0700, true);
        }
        $relativeRefFile = $relativeRefDir . '/source.' . strtolower($extension);
        $absoluteRefFile = storage_path('app/private/' . $relativeRefFile);

        if (!@rename($sourceTempPath, $absoluteRefFile)) {
            if (!@copy($sourceTempPath, $absoluteRefFile)) {
                throw new RuntimeException('reference_persist_failed');
            }
            @unlink($sourceTempPath);
        }
        @chmod($absoluteRefFile, 0600);

        return [
            'hash'      => hash_file('sha256', $absoluteRefFile) ?: '',
            'size'      => $sizeBytes,
            'extension' => strtolower($extension),
            'path'      => $relativeRefFile,
        ];
    }

    public function resolveFormat(string $key, ?User $actor = null): FormatContract
    {
        if (!$this->formats->has($key)) {
            $this->audit->denied(ExcelAuditActions::MODULE, ExcelAuditActions::FORMAT_UNKNOWN, $actor, [
                'format_key' => $key,
            ]);
            throw new RuntimeException('format_unknown');
        }
        return $this->formats->get($key);
    }

    public function markStarted(ExcelJob $job): void
    {
        $job->forceFill([
            'state'      => ExcelJob::STATE_PARSING,
            'started_at' => Carbon::now(),
        ])->save();

        $this->audit->success(ExcelAuditActions::MODULE, ExcelAuditActions::JOB_STARTED, $job->user,
            ExcelAuditMetadata::sanitize([
                'job_uuid'    => $job->uuid,
                'format_key'  => $job->format_key,
                'queue_driver' => (string) config('queue.default'),
                'worker_host' => gethostname() ?: null,
            ]),
        );
    }

    public function transition(ExcelJob $job, string $state): void
    {
        $job->forceFill(['state' => $state])->save();
    }

    public function recordOutcome(ExcelJob $job, int $recordIndex, string $status, ?string $detailCode = null): void
    {
        ExcelJobOutcome::create([
            'excel_job_id' => $job->getKey(),
            'record_index' => $recordIndex,
            'status'       => $status,
            'detail_code'  => $detailCode,
        ]);
    }

    /**
     * @param  array<string, int>  $counts  parsed/matched/ambiguous/conflict/error
     */
    public function markProcessed(ExcelJob $job, ?string $outputRelativePath, ?int $outputSize, array $counts): void
    {
        $started = $job->started_at;
        $completed = Carbon::now();
        $duration = $started ? max(0, $completed->diffInMilliseconds($started, true)) : null;

        $ttlHours = (int) config('excel_lab.retention.output_ttl_hours', 24);

        $job->forceFill([
            'state'             => ExcelJob::STATE_READY,
            'completed_at'      => $completed,
            'duration_ms'       => $duration,
            'output_path'       => $outputRelativePath,
            'output_size_bytes' => $outputSize,
            'output_expires_at' => $outputRelativePath ? Carbon::now()->addHours($ttlHours) : null,
            'parsed_count'      => $counts['parsed']    ?? 0,
            'matched_count'     => $counts['matched']   ?? 0,
            'ambiguous_count'   => $counts['ambiguous'] ?? 0,
            'conflict_count'    => $counts['conflict']  ?? 0,
            'error_count'       => $counts['error']     ?? 0,
        ])->save();

        $this->deleteInputIfNotRetained($job);
        $this->cleanupPreviewArtifacts($job);

        $this->audit->success(ExcelAuditActions::MODULE, ExcelAuditActions::JOB_PROCESSED, $job->user,
            ExcelAuditMetadata::sanitize([
                'job_uuid'         => $job->uuid,
                'format_key'       => $job->format_key,
                'duration_ms'      => $duration,
                'output_size'      => $outputSize,
                'parsed_count'     => $counts['parsed']    ?? 0,
                'matched_count'    => $counts['matched']   ?? 0,
                'ambiguous_count'  => $counts['ambiguous'] ?? 0,
                'conflict_count'   => $counts['conflict']  ?? 0,
                'error_count'      => $counts['error']     ?? 0,
            ]),
        );
    }

    public function markFailed(ExcelJob $job, string $failureCode): void
    {
        $job->forceFill([
            'state'        => ExcelJob::STATE_FAILED,
            'failure_code' => $failureCode,
            'completed_at' => Carbon::now(),
        ])->save();

        $this->audit->error(ExcelAuditActions::MODULE, ExcelAuditActions::JOB_FAILED, $job->user,
            ExcelAuditMetadata::sanitize([
                'job_uuid'         => $job->uuid,
                'failure_code'     => $failureCode,
                'state_at_failure' => $job->state,
            ]),
        );
    }

    /**
     * Phase 2: stop the pipeline at awaiting_confirm. The plan/diff JSON
     * has already been written to disk; here we record the lifecycle
     * transition, persist the parse/match counts so the SPA can render
     * them on the preview screen, and start the preview clock.
     *
     * @param  array<string, int>  $counts  parsed/matched/ambiguous/conflict/error
     */
    public function markAwaitingConfirm(ExcelJob $job, string $previewRelativePath, int $changedCount, int $unchangedCount, int $supersededCount = 0, array $counts = []): void
    {
        $minutes = (int) config('excel_lab.retention.preview_ttl_minutes', 30);
        $job->forceFill([
            'state'              => ExcelJob::STATE_AWAITING_CONFIRM,
            'preview_path'       => $previewRelativePath,
            'preview_expires_at' => Carbon::now()->addMinutes($minutes),
            'parsed_count'       => $counts['parsed']    ?? $job->parsed_count,
            'matched_count'      => $counts['matched']   ?? $job->matched_count,
            'ambiguous_count'    => $counts['ambiguous'] ?? $job->ambiguous_count,
            'conflict_count'     => $counts['conflict']  ?? $job->conflict_count,
            'error_count'        => $counts['error']     ?? $job->error_count,
            'superseded_count'   => $supersededCount,
        ])->save();

        // Note: keys deliberately use `_count` suffixes (not `_cells`) —
        // the audit redactor matches the substring `cell` and would
        // mask aggregate counts otherwise. Customer identifiers stay
        // out by virtue of these being scalars, not raw cell content.
        $this->audit->success(ExcelAuditActions::MODULE, ExcelAuditActions::JOB_PREVIEW_READY, $job->user,
            ExcelAuditMetadata::sanitize([
                'job_uuid'          => $job->uuid,
                'changed_count'     => $changedCount,
                'unchanged_count'   => $unchangedCount,
                'superseded_count'  => $supersededCount,
                'preview_ttl_min'   => $minutes,
            ]),
        );
    }

    /**
     * User pressed Confirm — record the audit row but keep the job in
     * awaiting_confirm until FinalizeExcelJob actually executes the
     * writes. The state machine is flipped to writing inside Finalize.
     */
    public function recordConfirm(ExcelJob $job, User $actor): void
    {
        $this->audit->success(ExcelAuditActions::MODULE, ExcelAuditActions::JOB_CONFIRMED, $actor,
            ExcelAuditMetadata::sanitize([
                'job_uuid'   => $job->uuid,
                'cross_user' => (int) $job->user_id !== (int) $actor->getKey(),
            ]),
        );
    }

    /**
     * Explicit cancel by the user (or admin). The job row stays for
     * audit; preview / reference files are unlinked.
     */
    public function markCancelled(ExcelJob $job, User $actor): void
    {
        $job->forceFill([
            'state'        => ExcelJob::STATE_FAILED,
            'failure_code' => 'cancelled',
            'completed_at' => Carbon::now(),
        ])->save();

        $this->cleanupPreviewArtifacts($job);

        $this->audit->success(ExcelAuditActions::MODULE, ExcelAuditActions::JOB_CANCELLED, $actor,
            ExcelAuditMetadata::sanitize([
                'job_uuid'   => $job->uuid,
                'cross_user' => (int) $job->user_id !== (int) $actor->getKey(),
            ]),
        );
    }

    /**
     * Pruner / scheduler-driven path. Stamps preview_expired_at and
     * cleans the saved plan + reference.
     */
    public function markPreviewExpired(ExcelJob $job): void
    {
        $job->forceFill([
            'state'              => ExcelJob::STATE_FAILED,
            'failure_code'       => 'preview_expired',
            'preview_expired_at' => Carbon::now(),
            'completed_at'       => Carbon::now(),
        ])->save();

        $this->cleanupPreviewArtifacts($job);

        $this->audit->success(ExcelAuditActions::MODULE, ExcelAuditActions::JOB_PREVIEW_EXPIRED, $job->user,
            ExcelAuditMetadata::sanitize(['job_uuid' => $job->uuid]),
        );
    }

    public function recordPreviewViewed(ExcelJob $job, User $actor): void
    {
        $this->audit->success(ExcelAuditActions::MODULE, ExcelAuditActions::JOB_PREVIEW_VIEWED, $actor,
            ExcelAuditMetadata::sanitize([
                'job_uuid'   => $job->uuid,
                'cross_user' => (int) $job->user_id !== (int) $actor->getKey(),
            ]),
        );
    }

    /**
     * Cleanup helper: unlink preview JSON and reference workbook.
     * Called from cancel / expire / post-confirm paths.
     */
    public function cleanupPreviewArtifacts(ExcelJob $job): void
    {
        if ($job->preview_path !== null) {
            $abs = $this->storage->resolveExisting((string) $job->preview_path, ExcelStorage::KIND_PREVIEW);
            if ($abs !== null) {
                @unlink($abs);
            }
            $job->forceFill(['preview_path' => null])->save();
        }
        $this->deleteReference($job);
    }

    public function markVerifyFailed(ExcelJob $job, int $mismatchedCells, ?int $outputSize, ?string $unverifiedRelativePath = null): void
    {
        $duration = $job->started_at
            ? max(0, Carbon::now()->diffInMilliseconds($job->started_at, true))
            : null;

        $ttlHours = (int) config('excel_lab.retention.output_ttl_hours', 24);

        $job->forceFill([
            'state'                  => ExcelJob::STATE_FAILED,
            'failure_code'           => 'verify_failed',
            'completed_at'           => Carbon::now(),
            'unverified_output_path' => $unverifiedRelativePath,
            // The unverified file shares the regular output's TTL so
            // the pruner cleans it on the same schedule.
            'output_expires_at'      => $unverifiedRelativePath !== null
                ? Carbon::now()->addHours($ttlHours)
                : $job->output_expires_at,
        ])->save();

        $this->audit->error(ExcelAuditActions::MODULE, ExcelAuditActions::JOB_VERIFY_FAILED, $job->user,
            ExcelAuditMetadata::sanitize([
                'job_uuid'          => $job->uuid,
                'mismatched_count'  => $mismatchedCells,
                'duration_ms'       => $duration,
                'output_size'       => $outputSize,
            ]),
        );
    }

    /**
     * Service-layer ownership check. 404-style "not_found" semantics so a
     * non-owner cannot probe existence by toggling between 403/404.
     * Admin always passes; the cross-user audit row is fired by
     * recordCrossUserAccess().
     */
    public function assertCanView(ExcelJob $job, User $actor): void
    {
        if ($actor->is_admin) {
            return;
        }
        if ((int) $job->user_id !== (int) $actor->getKey()) {
            throw new RuntimeException('job_not_found');
        }
    }

    public function recordCrossUserAccess(ExcelJob $job, User $actor, string $action): void
    {
        if ((int) $job->user_id === (int) $actor->getKey()) {
            return;
        }
        $this->audit->success(ExcelAuditActions::MODULE, $action, $actor, ExcelAuditMetadata::sanitize([
            'job_uuid'    => $job->uuid,
            'cross_user'  => true,
            'job_user_id' => (int) $job->user_id,
        ]));
    }

    public function recordDownload(ExcelJob $job, User $actor): void
    {
        $this->audit->success(ExcelAuditActions::MODULE, ExcelAuditActions::JOB_DOWNLOADED, $actor,
            ExcelAuditMetadata::sanitize([
                'job_uuid'    => $job->uuid,
                'output_size' => $job->output_size_bytes,
                'cross_user'  => (int) $job->user_id !== (int) $actor->getKey(),
            ]),
        );
    }

    private function deleteInputIfNotRetained(ExcelJob $job): void
    {
        if ($job->input_retain_until !== null && $job->input_retain_until->isFuture()) {
            return;
        }
        if ($job->input_path === null) {
            return;
        }
        $absolute = $this->storage->resolveExisting($job->input_path, ExcelStorage::KIND_INPUT);
        if ($absolute !== null) {
            @unlink($absolute);
        }
        $job->forceFill([
            'input_path'       => null,
            'input_deleted_at' => Carbon::now(),
        ])->save();
    }

    private function deleteReference(ExcelJob $job): void
    {
        // The reference workbook is sensitive (it carries customer data
        // by definition for inventory-update). Always remove it after
        // processing — there is no opt-in retention for the reference.
        if ($job->reference_path === null) {
            return;
        }
        $absolute = $this->storage->resolveExisting($job->reference_path, ExcelStorage::KIND_REFERENCE);
        if ($absolute !== null) {
            @unlink($absolute);
        }
        $job->forceFill([
            'reference_path'       => null,
            'reference_deleted_at' => Carbon::now(),
        ])->save();
    }
}
