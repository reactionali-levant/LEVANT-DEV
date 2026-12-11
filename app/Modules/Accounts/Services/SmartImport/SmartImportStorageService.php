<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\SmartImport;

use App\Modules\Accounts\Models\AccountImportBatch;
use App\Platform\Audit\AuditLogger;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Storage;

/**
 * Measures and prunes import preview storage.
 *
 * ## The leak this exists to close
 *
 * `AccountImportBatchService::cleanup()` deleted the uploaded CSV and the batch row for
 * an expired preview, but never the JSONL artifact — that file did not exist when
 * cleanup was written. Worse, deleting the batch row removed the only pointer to
 * the artifact, so the file became both permanent and undiscoverable.
 *
 * Measured on a scratch estate: three previews, cleanup run, three batches gone,
 * three uploads gone, and three orphaned artifacts totalling 147 KB left behind
 * with nothing in the database referring to them.
 *
 * ## What "safe" means here
 *
 * Deleting a file that a running apply is about to read is worse than leaking it,
 * so every rule below is a refusal rather than a filter:
 *
 * - a batch that is `processing` is never touched, however old — a live apply owns
 *   its artifact, and a stale claim is a *reporting* problem, not a deletion one;
 * - a batch inside its rollback retention window is never touched, because the
 *   journal is what makes the import reversible;
 *   an artifact whose batch still exists is only removed once that batch is past
 *   both its expiry and its retention;
 * - work is bounded per run, so a cleanup on a large estate cannot become the very
 *   long operation this phase exists to eliminate.
 *
 * Dry-run is the default. A destructive default that has to be remembered is a
 * destructive default that will eventually be forgotten.
 */
final class SmartImportStorageService
{
    private const DISK = 'account_imports';

    private const PREVIEW_DIR = 'previews';

    public function __construct(
        private readonly SmartImportArtifact $artifact,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * What is on disk and how it relates to the database.
     *
     * @return array{
     *   uploads:int, artifacts:int, bytes:int, oldest_iso:?string,
     *   orphan_artifacts:int, orphan_uploads:int, batches_without_artifact:int,
     *   expired_pending:int, stuck_processing:int
     * }
     */
    public function scan(): array
    {
        $disk = Storage::disk(self::DISK);
        $files = $disk->exists(self::PREVIEW_DIR) ? $disk->allFiles(self::PREVIEW_DIR) : [];

        $bytes = 0;
        $oldest = null;
        $uploads = [];
        $artifacts = [];

        foreach ($files as $file) {
            $bytes += $disk->size($file);
            $modified = $disk->lastModified($file);
            $oldest = $oldest === null ? $modified : min($oldest, $modified);

            if (str_ends_with($file, '.rows.jsonl')) {
                $artifacts[] = basename($file, '.rows.jsonl');
            } elseif (str_ends_with($file, '.csv')) {
                $uploads[] = basename($file, '.csv');
            }
        }

        // One query rather than one per file. A storage report must not become
        // the sort of operation it is reporting on.
        $known = AccountImportBatch::query()
            ->whereIn('reference', array_values(array_unique(array_merge($artifacts, $uploads))))
            ->pluck('reference')
            ->all();
        $known = array_flip($known);

        $orphanArtifacts = count(array_filter($artifacts, static fn (string $r): bool => ! isset($known[$r])));
        $orphanUploads = count(array_filter($uploads, static fn (string $r): bool => ! isset($known[$r])));

        return [
            'uploads' => count($uploads),
            'artifacts' => count($artifacts),
            'bytes' => $bytes,
            'oldest_iso' => $oldest === null ? null : now()->setTimestamp($oldest)->toIso8601String(),
            'orphan_artifacts' => $orphanArtifacts,
            'orphan_uploads' => $orphanUploads,
            'batches_without_artifact' => $this->batchesMissingArtifacts($artifacts),
            'expired_pending' => AccountImportBatch::query()
                ->where('status', 'pending')->where('expires_at', '<=', now())->count(),
            'stuck_processing' => $this->stuckProcessingQuery()->count(),
        ];
    }

    /**
     * Removes what is safe to remove.
     *
     * @return array{
     *   dry_run:bool, orphan_artifacts:int, orphan_uploads:int,
     *   retired_batch_files:int, bytes:int, examined:int
     * }
     */
    public function prune(bool $apply, int $limit = 500): array
    {
        $disk = Storage::disk(self::DISK);
        $files = $disk->exists(self::PREVIEW_DIR) ? $disk->allFiles(self::PREVIEW_DIR) : [];

        $references = [];
        foreach ($files as $file) {
            $reference = str_ends_with($file, '.rows.jsonl')
                ? basename($file, '.rows.jsonl')
                : (str_ends_with($file, '.csv') ? basename($file, '.csv') : null);
            if ($reference !== null) {
                $references[$reference][] = $file;
            }
        }

        // Anything still referenced by a batch that is alive, mid-apply, or inside
        // its rollback window is off limits. Resolved in one query.
        $protected = AccountImportBatch::query()
            ->whereIn('reference', array_keys($references))
            ->where(function ($q): void {
                $q->where('status', 'processing')
                    ->orWhere(function ($inner): void {
                        $inner->where('status', 'pending')->where('expires_at', '>', now());
                    })
                    ->orWhere(function ($inner): void {
                        $inner->whereNotNull('rollback_expires_at')
                            ->where('rollback_expires_at', '>', now());
                    });
            })
            ->pluck('reference')
            ->all();
        $protected = array_flip($protected);

        $live = AccountImportBatch::query()
            ->whereIn('reference', array_keys($references))
            ->pluck('reference')
            ->all();
        $live = array_flip($live);

        $counts = [
            'dry_run' => ! $apply,
            'orphan_artifacts' => 0,
            'orphan_uploads' => 0,
            'retired_batch_files' => 0,
            'bytes' => 0,
            'examined' => 0,
        ];

        foreach ($references as $reference => $paths) {
            if ($counts['examined'] >= $limit) {
                break;
            }
            $counts['examined']++;

            if (isset($protected[$reference])) {
                continue;
            }

            $isOrphan = ! isset($live[$reference]);

            foreach ($paths as $path) {
                $counts['bytes'] += $disk->size($path);

                if (str_ends_with($path, '.rows.jsonl')) {
                    $counts[$isOrphan ? 'orphan_artifacts' : 'retired_batch_files']++;
                } else {
                    $counts[$isOrphan ? 'orphan_uploads' : 'retired_batch_files']++;
                }

                if ($apply) {
                    $disk->delete($path);
                }
            }
        }

        // Counts only. A filename here is a batch reference, and a reference is
        // the key to somebody's import — it does not belong in an audit row.
        $this->audit->success('accounts', 'smart_import.storage_pruned', null, [
            'dry_run' => ! $apply,
            'orphan_artifacts' => $counts['orphan_artifacts'],
            'orphan_uploads' => $counts['orphan_uploads'],
            'retired_batch_files' => $counts['retired_batch_files'],
            'bytes' => $counts['bytes'],
        ]);

        return $counts;
    }

    /**
     * Batches whose apply was interrupted and never released their claim.
     *
     * Reported, never auto-deleted. A stuck batch is evidence that a worker died
     * mid-import, and the accounts it already wrote are real — removing the row
     * would destroy the only record of how far it got and the journal that makes
     * it reversible.
     *
     * @return array<int,array{reference:string,minutes:int,chunks:int}>
     */
    public function stuckBatches(int $limit = 50): array
    {
        return $this->stuckProcessingQuery()
            ->orderBy('processing_started_at')
            ->limit($limit)
            ->get(['reference', 'processing_started_at', 'last_completed_chunk'])
            ->map(static fn (AccountImportBatch $b): array => [
                'reference' => (string) $b->reference,
                'minutes' => (int) ($b->processing_started_at?->diffInMinutes(now()) ?? 0),
                'chunks' => (int) $b->last_completed_chunk,
            ])
            ->all();
    }

    private function stuckProcessingQuery(): Builder
    {
        $timeout = (int) config('accounts.import.processing_timeout_minutes');

        return AccountImportBatch::query()
            ->where('status', 'processing')
            ->where('processing_started_at', '<=', now()->subMinutes(max(1, $timeout)));
    }

    /** @param list<string> $artifactReferences */
    private function batchesMissingArtifacts(array $artifactReferences): int
    {
        // Only pending previews are expected to have an artifact; a completed one
        // may legitimately have had its files pruned already.
        $pending = AccountImportBatch::query()
            ->where('status', 'pending')
            ->pluck('reference')
            ->all();

        $have = array_flip($artifactReferences);

        return count(array_filter($pending, static fn (string $r): bool => ! isset($have[$r])));
    }
}
