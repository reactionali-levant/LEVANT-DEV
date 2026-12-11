<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\SmartImport;

use App\Models\User;
use App\Modules\Accounts\Enums\AllocationStatus;
use App\Modules\Accounts\Enums\ServiceStatus;
use App\Modules\Accounts\Models\AccountImportBatch;
use App\Modules\Accounts\Models\AccountImportJournalEntry;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\EntityDistributionPlaceAssignment;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\AccountScopeResolver;
use App\Modules\Accounts\Services\DistributionPlacePublicCodeService;
use App\Modules\Accounts\Services\ServiceStatusTransitionService;
use App\Modules\Accounts\Services\UserAssignmentService;
use App\Modules\Accounts\ValueObjects\NormalizedName;
use App\Platform\Audit\AuditLogger;
use App\Platform\Auth\Services\PlatformPermissionService;
use Illuminate\Database\DeadlockException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Applies a smart-import preview: creates the missing hierarchy, then the accounts.
 *
 * ## Why this is not one transaction
 *
 * A 10,000-row file inside a single transaction holds row locks for the whole run,
 * blocks every concurrent writer, and grows an undo log that makes the rollback as
 * expensive as the work. Worse, if it dies at row 9,900 the operator learns nothing
 * except "it failed" — there is no record of how far it got, so the retry starts
 * over and the same timeout happens again.
 *
 * So the work is split into four stages with **many short transactions**:
 *
 *   1. **Claim** — one small transaction takes the batch under a row lock.
 *   2. **Hierarchy** — one short transaction, parent-first. Small and bounded by
 *      how much hierarchy is missing, never by row count, so it is safe to keep
 *      atomic: half-created hierarchy is the one thing that must not survive.
 *   3. **Accounts** — bounded chunks, one transaction each, with a progress
 *      checkpoint after every chunk, and **one savepoint per row inside the
 *      chunk**. An interrupted run resumes from the last completed chunk instead
 *      of redoing work, and a single failing row rolls back to its own savepoint
 *      rather than discarding its neighbours. The chunk is a batching decision;
 *      it must not become a shared failure domain.
 *   4. **Finalize** — one small transaction records the outcome and releases.
 *
 * The consequence is deliberate and worth stating plainly: a failure part-way
 * leaves earlier chunks applied. That is why every write is journalled, so the
 * existing rollback path can undo exactly what happened rather than guessing.
 *
 * ## Why the preview is not trusted
 *
 * The preview's stored plan is a *description*, not a permission. Between preview
 * and apply the actor's role can change, their scope grant can be revoked, another
 * operator can create the hierarchy this plan proposes, or the hierarchy can be
 * deactivated. So this service re-reads the actor, re-resolves the scope, re-reads
 * the original file, re-verifies its hash, and re-resolves every row from scratch.
 *
 * Nothing about what gets written is read out of `summary`. If that seems wasteful,
 * consider the alternative: a stored plan that says "create classification X" would
 * be a stored authorization to create it, replayable by whoever can reach the apply
 * endpoint, long after the grant that justified it was taken away.
 *
 * ## Why hierarchy is resolved twice
 *
 * Stage 2 creates the missing records; stage 3 then resolves the rows *again*
 * rather than threading a name-to-id substitution map through from stage 2. The
 * second pass finds the records that now exist, through the same code path as any
 * other resolution. One resolver, one definition of a match — a substitution map
 * would be a second, parallel answer to "which place is this row about", and the
 * two would eventually disagree.
 */
final class SmartImportApplyService
{
    private const DISK = 'account_imports';

    public const ERR_NOT_FOUND = 'import_not_found';

    public const ERR_DENIED = 'permission_denied';

    public const ERR_EXPIRED = 'import_expired';

    public const ERR_IN_PROGRESS = 'import_in_progress';

    public const ERR_FILE_MISSING = 'import_file_missing';

    public const ERR_HASH = 'import_hash_mismatch';

    public const ERR_STATE = 'import_state_conflict';

    public const ERR_NOTHING = 'import_has_no_applicable_rows';

    public const ERR_ACTOR_BUSY = 'import_actor_limit_reached';

    public const ERR_SYSTEM_BUSY = 'import_system_limit_reached';

    public const ERR_TOO_MANY_ROWS = 'smart_import_apply_row_limit_exceeded';

    public function __construct(
        private readonly SmartImportRowStream $stream,
        private readonly HierarchyResolutionService $hierarchy,
        private readonly PlatformPermissionService $permissions,
        private readonly UserAssignmentService $assignments,
        private readonly DistributionPlacePublicCodeService $codes,
        private readonly AuditLogger $audit,
        private readonly ServiceStatusTransitionService $serviceStatus,
        private readonly AccountScopeResolver $scopes,
    ) {}

    /**
     * The refusals worth answering before an apply is queued.
     *
     * A courtesy, not the decision. Everything here is checked again inside
     * `apply()` when the worker runs it, because authority can be narrowed
     * between the click and the run, and the run is what writes. What this
     * buys is an operator learning "you may not do this" from the button
     * rather than from a status poll thirty seconds later.
     *
     * Deliberately cheap: no row count, no duplicate index, no parse. Those
     * read the whole file, which is the work the queue exists to move off
     * the request.
     *
     * @throws InvalidArgumentException
     */
    public function precheck(User $actor, string $reference): AccountImportBatch
    {
        $canonical = User::query()->find($actor->getKey());
        if ($canonical === null) {
            throw new InvalidArgumentException(self::ERR_DENIED);
        }

        $scope = SmartImportScope::for($canonical, $this->permissions, $this->assignments);
        $batch = AccountImportBatch::query()->where('reference', $reference)->first();

        if (! $scope->canApply
            || $batch === null
            || (int) $batch->actor_user_id !== (int) $canonical->getKey()) {
            // One answer for "not yours" and "not found", so a response
            // cannot confirm that somebody else's reference exists.
            $this->audit->denied('accounts', 'smart_import.apply_denied', $canonical, [
                'batch_reference' => $reference,
                'reason' => $batch === null ? self::ERR_NOT_FOUND : self::ERR_DENIED,
            ]);
            throw new InvalidArgumentException($batch === null ? self::ERR_NOT_FOUND : self::ERR_DENIED);
        }

        if (! $scope->allowsMode((string) $batch->mode)) {
            $this->audit->denied('accounts', 'smart_import.apply_denied', $canonical, [
                'batch_reference' => $batch->reference,
                'reason' => self::ERR_DENIED,
            ]);
            throw new InvalidArgumentException(self::ERR_DENIED);
        }

        if (in_array($batch->status, ['completed', 'partial'], true)) {
            return $batch;
        }

        if (in_array($batch->status, ['queued', 'processing'], true)
            && $batch->processing_started_at?->gt(
                now()->subMinutes((int) config('accounts.import.processing_timeout_minutes')),
            )) {
            throw new InvalidArgumentException(self::ERR_IN_PROGRESS);
        }

        if ($batch->status === 'pending' && $batch->expires_at !== null && $batch->expires_at->isPast()) {
            throw new InvalidArgumentException(self::ERR_EXPIRED);
        }

        if (! Storage::disk(self::DISK)->exists($batch->storage_key)) {
            throw new InvalidArgumentException(self::ERR_FILE_MISSING);
        }

        $this->assertConcurrencyBudget($batch, $canonical);

        return $batch;
    }

    /**
     * Mark a batch as handed to the queue.
     *
     * Under a row lock, and refusing anything already in flight, so pressing
     * the button twice dispatches one job rather than two that then fight
     * over the claim.
     *
     * `processing_started_at` is stamped here rather than when the worker
     * picks it up: it is what the staleness check reads, and a batch that
     * sat in a queue nobody was draining has to age out too.
     */
    public function markQueued(AccountImportBatch $batch): void
    {
        DB::transaction(function () use ($batch): void {
            $locked = AccountImportBatch::query()->lockForUpdate()->find($batch->id);
            if ($locked === null) {
                throw new InvalidArgumentException(self::ERR_NOT_FOUND);
            }
            if (in_array($locked->status, ['completed', 'partial'], true)) {
                throw new InvalidArgumentException(self::ERR_STATE);
            }
            if (in_array($locked->status, ['queued', 'processing'], true)
                && $locked->processing_started_at?->gt(
                    now()->subMinutes((int) config('accounts.import.processing_timeout_minutes')),
                )) {
                throw new InvalidArgumentException(self::ERR_IN_PROGRESS);
            }

            $locked->forceFill([
                'status' => 'queued',
                'failure_code' => null,
                'processing_started_at' => now(),
            ])->save();
        }, 3);
    }

    /**
     * @return array<string,mixed>
     */
    public function apply(User $actor, string $reference): array
    {
        // -- Stage 0: guards -------------------------------------------------
        //
        // Re-read the actor. The session copy was loaded when the request began
        // and may predate a role change; authority is decided from the database.
        $canonical = User::query()->find($actor->getKey());
        if ($canonical === null) {
            throw new InvalidArgumentException(self::ERR_DENIED);
        }

        // Fresh counts per run. See the properties' own notes.
        $this->withheld = [];
        $this->serviceStatusRefused = [];
        $this->machineColumnIgnored = 0;

        $scope = SmartImportScope::for($canonical, $this->permissions, $this->assignments);
        if (! $scope->canApply) {
            $this->audit->denied('accounts', 'smart_import.apply_denied', $canonical, [
                'reason' => self::ERR_DENIED,
            ]);
            throw new InvalidArgumentException(self::ERR_DENIED);
        }

        $batch = AccountImportBatch::query()->where('reference', $reference)->first();
        if ($batch === null) {
            throw new InvalidArgumentException(self::ERR_NOT_FOUND);
        }

        // A preview belongs to whoever created it. Applying somebody else's is
        // refused even for an admin: the preview was resolved against *their*
        // scope, so applying it under a different actor would apply decisions
        // this actor never made and may not be entitled to.
        if ((int) $batch->actor_user_id !== (int) $canonical->getKey()) {
            $this->audit->denied('accounts', 'smart_import.apply_denied', $canonical, [
                'batch_reference' => $batch->reference,
                'reason' => self::ERR_DENIED,
            ]);
            throw new InvalidArgumentException(self::ERR_DENIED);
        }

        // The mode's own key, re-checked here and not merely at preview. The
        // preview is a description, never a permission: a grant can be narrowed
        // between the two calls, and the apply is the one that writes.
        if (! $scope->allowsMode((string) $batch->mode)) {
            $this->audit->denied('accounts', 'smart_import.apply_denied', $canonical, [
                'batch_reference' => $batch->reference,
                'reason' => self::ERR_DENIED,
            ]);
            throw new InvalidArgumentException(self::ERR_DENIED);
        }

        // Already finished. Returning the stored result rather than re-running
        // makes a double-submit — or an impatient retry — harmless.
        if (in_array($batch->status, ['completed', 'partial'], true)) {
            return $this->storedResult($batch);
        }

        // `queued` is this run's own marker, set by the controller before the
        // job was dispatched, so it is not a reason to refuse — the worker
        // arriving IS the thing that was queued. `processing` still is: two
        // workers on one batch is what the claim exists to stop, and refusing
        // early is cheaper than letting the second discover it mid-file.
        if ($batch->status === 'processing'
            && $batch->processing_started_at?->gt(
                now()->subMinutes((int) config('accounts.import.processing_timeout_minutes')),
            )) {
            throw new InvalidArgumentException(self::ERR_IN_PROGRESS);
        }

        if ($batch->status === 'pending' && $batch->expires_at !== null && $batch->expires_at->isPast()) {
            throw new InvalidArgumentException(self::ERR_EXPIRED);
        }

        if (! Storage::disk(self::DISK)->exists($batch->storage_key)) {
            throw new InvalidArgumentException(self::ERR_FILE_MISSING);
        }

        // The upload is the source of truth, and this is what makes that claim
        // real: if the bytes changed since preview, the preview described a
        // different file and consenting to it consented to nothing.
        $path = Storage::disk(self::DISK)->path($batch->storage_key);
        $observed = hash_file('sha256', $path);
        if (! is_string($observed) || ! hash_equals((string) $batch->file_hash, $observed)) {
            $this->audit->error('accounts', 'smart_import.failed', $canonical, [
                'batch_reference' => $batch->reference,
                'failure_code' => self::ERR_HASH,
            ]);
            throw new InvalidArgumentException(self::ERR_HASH);
        }

        // Deliberately NOT reader->analyze(): that returns every row, which for a
        // 10,000-row file means holding the whole thing in memory twice. The file
        // is streamed a chunk at a time in both stages below. What is needed up
        // front is only whether there is anything at all, and how many rows there
        // are for the progress figures — both cheap to count without keeping them.
        // One pass over the file to see every repeat, before anything is
        // claimed or written. The preview reached its verdict from the same
        // bytes — the hash above proves they are the same bytes — so the two
        // agree about which rows are planned.
        $duplicates = DuplicateRowIndex::build(
            $this->stream->rows($path, (int) config('accounts.smart_import.max_rows')),
        );

        $rowCount = $this->countRows($path, $duplicates);
        if ($rowCount === 0) {
            throw new InvalidArgumentException(self::ERR_NOTHING);
        }

        // Checked here — before the claim, before the hierarchy stage, before any
        // mutation — so an oversized batch costs nothing and leaves nothing.
        //
        // Deliberately re-derived from the file rather than read from the stored
        // summary: a batch previewed while the limit was higher must still be
        // refused now. The preview is a description, not a permit, and that
        // applies to size exactly as it applies to authority.
        $applyLimit = (int) config('accounts.smart_import.apply_max_rows');
        if ($applyLimit > 0 && $rowCount > $applyLimit) {
            $this->audit->denied('accounts', 'smart_import.apply_denied', $canonical, [
                'batch_reference' => $batch->reference,
                'reason' => self::ERR_TOO_MANY_ROWS,
                'rows' => $rowCount,
                'limit' => $applyLimit,
            ]);

            throw new SmartImportRowLimitExceeded($rowCount, $applyLimit);
        }

        // -- Stage 0b: concurrency budget ------------------------------------
        //
        // Checked before the claim is taken, because the claim is per-batch: it
        // stops two workers fighting over one import, not one operator starting
        // several. An apply is the heaviest thing the platform does inside a
        // request, so admitting five of them concurrently is how the database
        // gets saturated by a single well-meaning user.
        $this->assertConcurrencyBudget($batch, $canonical);

        // -- Stage 1: claim --------------------------------------------------
        //
        // A random claim id, checked by every later transaction. Two operators
        // pressing apply at the same moment both pass the status guard above —
        // that check is not atomic — so the claim is what actually decides. The
        // loser's writes are refused when its claim id no longer matches.
        $claimId = bin2hex(random_bytes(16));
        DB::transaction(function () use ($batch, $canonical, $claimId): void {
            $locked = AccountImportBatch::query()->lockForUpdate()->find($batch->id);
            if ($locked === null || in_array($locked->status, ['completed', 'partial'], true)) {
                throw new InvalidArgumentException(self::ERR_STATE);
            }
            $locked->forceFill([
                'status' => 'processing',
                'processing_started_at' => now(),
                'processing_by_user_id' => $canonical->getKey(),
                'processing_claim_id' => $claimId,
                'failed_at' => null,
                'failure_code' => null,
            ])->save();
        }, 3);

        $batch->refresh();

        $this->audit->success('accounts', 'smart_import.apply_started', $canonical, [
            'batch_id' => (int) $batch->getKey(),
            'batch_reference' => $batch->reference,
            'mode' => $batch->mode,
            'rows' => $rowCount,
            'resumed_from_chunk' => (int) $batch->last_completed_chunk,
        ]);

        try {
            $created = $this->applyHierarchy($batch, $path, $scope, $canonical, $claimId, $duplicates);
            $counts = $this->applyAccounts($batch, $path, $rowCount, $scope, $canonical, $claimId, $duplicates);
            $result = $this->finalize($batch, $canonical, $claimId, $created, $counts);
        } catch (Throwable $e) {
            $code = $e instanceof RuntimeException || $e instanceof InvalidArgumentException
                ? $e->getMessage()
                : 'smart_import_failed';

            DB::transaction(function () use ($batch, $claimId, $code): void {
                $locked = AccountImportBatch::query()->lockForUpdate()->find($batch->id);
                if ($locked !== null && hash_equals((string) $locked->processing_claim_id, $claimId)) {
                    $locked->forceFill([
                        'status' => 'failed',
                        'failed_at' => now(),
                        'failure_code' => mb_substr($code, 0, 64),
                        'processing_claim_id' => null,
                    ])->save();
                }
            }, 3);

            // A failure code and how far it got. Never the exception message or
            // trace — those quote the data that caused them.
            $this->audit->error('accounts', 'smart_import.failed', $canonical, [
                'batch_reference' => $batch->reference,
                'failure_code' => mb_substr($code, 0, 64),
                'completed_chunks' => (int) $batch->fresh()?->last_completed_chunk,
            ]);

            throw new RuntimeException($code, previous: $e);
        }

        return $result;
    }

    // -- Stage 2: hierarchy --------------------------------------------------

    /**
     * Creates the missing hierarchy, parents before children, in one transaction.
     *
     * Atomic because it is *small* — bounded by how much hierarchy is missing, not
     * by how many rows named it. Twenty-five rows naming one absent entity create
     * it once, because the plan deduplicates on (parent, normalised name).
     *
     * Re-planned here from the file rather than read from the stored summary: a
     * name the preview proposed may exist by now, created by somebody else, and
     * creating it again would either collide on the unique index or fork the
     * hierarchy. Re-resolving means "already there" is simply not a proposal.
     *
     * @return array{classifications:int,entities:int,distribution_places:int}
     */
    private function applyHierarchy(
        AccountImportBatch $batch,
        string $path,
        SmartImportScope $scope,
        User $actor,
        string $claimId,
        DuplicateRowIndex $duplicates,
    ): array {
        $plan = new HierarchyPlan;
        foreach ($this->chunksOf($path, $duplicates) as $chunk) {
            // The matched accounts, because a blank hierarchy cell resolves to
            // what the account already has — so what needs creating cannot be
            // known from the file alone.
            $existing = $this->matchedAccounts($chunk);
            $this->hierarchy->prime($chunk, $existing);
            foreach ($chunk as $row) {
                $resolution = $this->hierarchy->resolve(
                    $row, $scope, $existing[(string) ($row['account_number'] ?? '')] ?? null,
                );
                if ($resolution->needsCreation() && ! $resolution->isBlocked()) {
                    $plan->add($resolution);
                }
            }
        }

        // Where creation authority is actually enforced: the resolver returns
        // `REQUIRES_ADMIN` for a creation this scope may not make, and only
        // non-blocked resolutions are added above. So the plan cannot contain an
        // unauthorised creation in the first place.
        //
        // The `canCreate*` checks inside the transaction below are therefore
        // redundant today, and that is stated rather than implied: removing them
        // breaks no test, because the resolver has already refused. They are kept
        // as a second, independent check at the write point so that a future change
        // to how the plan is built — reading it from the stored summary, say — fails
        // closed instead of silently becoming a stored authorisation to create.
        $created = ['classifications' => 0, 'entities' => 0, 'distribution_places' => 0, 'assignments' => 0];
        if ($plan->isEmpty()) {
            return $created;
        }

        $entries = $plan->toArray();

        DB::transaction(function () use ($batch, $entries, $plan, $scope, $actor, $claimId, &$created): void {
            $locked = AccountImportBatch::query()->lockForUpdate()->find($batch->id);
            if ($locked === null
                || $locked->status !== 'processing'
                || ! hash_equals((string) $locked->processing_claim_id, $claimId)) {
                throw new RuntimeException('smart_import_claim_lost');
            }

            // Names created in this transaction, so a child can find a parent
            // that has no id anywhere else yet.
            $classificationIds = [];

            foreach ($entries['classifications'] as $entry) {
                if (! $scope->canCreateClassifications) {
                    throw new RuntimeException('smart_import_hierarchy_not_permitted');
                }
                $normalized = $this->normalized($entry['name']);
                $existing = Classification::query()->where('name_normalized', $normalized)->first();
                if ($existing !== null) {
                    $classificationIds[$normalized] = (int) $existing->getKey();

                    continue;
                }
                $record = new Classification;
                $record->forceFill([
                    'name' => $entry['name'],
                    'name_normalized' => $normalized,
                    'is_active' => true,
                    'created_by_user_id' => $actor->getKey(),
                ])->save();
                $classificationIds[$normalized] = (int) $record->getKey();
                $created['classifications']++;
            }

            $entityIds = [];

            foreach ($entries['entities'] as $entry) {
                if (! $scope->canCreateEntities) {
                    throw new RuntimeException('smart_import_hierarchy_not_permitted');
                }
                $parentId = $entry['classification_id'] !== null
                    ? (int) $entry['classification_id']
                    : ($classificationIds[$this->normalized((string) $entry['classification_name'])] ?? null);

                if ($parentId === null) {
                    // The parent was neither resolved nor created. Creating a
                    // child anyway would put it under the wrong branch.
                    throw new RuntimeException('smart_import_hierarchy_parent_missing');
                }

                $normalized = $this->normalized($entry['name']);
                $key = $parentId."\0".$normalized;
                $existing = Entity::query()
                    ->where('classification_id', $parentId)
                    ->where('name_normalized', $normalized)
                    ->first();
                if ($existing !== null) {
                    $entityIds[$key] = (int) $existing->getKey();

                    continue;
                }
                $record = new Entity;
                $record->forceFill([
                    'classification_id' => $parentId,
                    'name' => $entry['name'],
                    'name_normalized' => $normalized,
                    'is_active' => true,
                    'created_by_user_id' => $actor->getKey(),
                ])->save();
                $entityIds[$key] = (int) $record->getKey();
                $created['entities']++;
            }

            /*
             * One Place per (Classification, name), then a link for every branch.
             *
             * Keyed per Entity, a workbook naming المركزية for fifty branches
             * created fifty Places — fifty identical-looking records, fifty
             * public codes, and afterwards no way to say which one the requests
             * were filed against. A Place is shared through
             * `entity_distribution_place_assignments`, so the Place is created
             * once and the sharing is what gets repeated.
             */
            foreach ($plan->placeEntries() as $entry) {
                if (! $scope->canCreatePlaces) {
                    throw new RuntimeException('smart_import_hierarchy_not_permitted');
                }

                $classificationId = $entry['classification_id'] !== null
                    ? (int) $entry['classification_id']
                    : ($classificationIds[$this->normalized((string) $entry['classification_name'])] ?? null);
                if ($classificationId === null) {
                    throw new RuntimeException('smart_import_hierarchy_parent_missing');
                }

                // Every branch that named this Place, as ids. Order follows the
                // file, so the Entity a new Place is created under is the first
                // one that referenced it — deterministic, and re-derivable.
                $branchIds = [];
                foreach ($entry['entities'] as $reference) {
                    $branchId = $reference['id'] !== null
                        ? (int) $reference['id']
                        : ($entityIds[$classificationId."\0".$this->normalized((string) $reference['name'])] ?? null);
                    if ($branchId === null) {
                        throw new RuntimeException('smart_import_hierarchy_parent_missing');
                    }
                    $branchIds[$branchId] = true;
                }
                $branchIds = array_keys($branchIds);
                if ($branchIds === []) {
                    throw new RuntimeException('smart_import_hierarchy_parent_missing');
                }

                $normalized = $this->normalized($entry['name']);

                // Re-resolved rather than trusted: another run may have created
                // it since the preview, and reachability is a Classification
                // question, not an Entity one.
                $placeId = $this->placeInClassification($classificationId, $normalized);
                if ($placeId === null) {
                    $record = new DistributionPlace;
                    $record->forceFill([
                        'entity_id' => $branchIds[0],
                        'name' => $entry['name'],
                        'name_normalized' => $normalized,
                        'is_active' => true,
                        'created_by_user_id' => $actor->getKey(),
                    ])->save();

                    // Every place gets its public code at creation, from the same
                    // service the rest of the platform uses. A place created by
                    // import is not a second-class place.
                    $this->codes->assign($record);
                    $placeId = (int) $record->getKey();
                    $created['distribution_places']++;
                }

                foreach ($branchIds as $branchId) {
                    $created['assignments'] += $this->linkPlace($branchId, $placeId, $actor) ? 1 : 0;
                }
            }

            // Links between records that both already existed — a shared depot
            // gaining another branch, with nothing created at all.
            foreach ($plan->existingAssignments() as $assignment) {
                if (! $scope->canCreatePlaces) {
                    throw new RuntimeException('smart_import_hierarchy_not_permitted');
                }
                $created['assignments'] += $this->linkPlace(
                    $assignment['entity_id'], $assignment['distribution_place_id'], $actor,
                ) ? 1 : 0;
            }
        }, 3);

        // Counts only. Never the names — they are imported values.
        $this->audit->success('accounts', 'smart_import.hierarchy_applied', $actor, [
            'batch_reference' => $batch->reference,
            'classifications_created' => $created['classifications'],
            'entities_created' => $created['entities'],
            'places_created' => $created['distribution_places'],
            'assignments_created' => $created['assignments'],
        ]);

        return $created;
    }

    // -- Stage 3: accounts ---------------------------------------------------

    /**
     * Writes the accounts in bounded chunks, one transaction and one checkpoint each.
     *
     * Resumes at `last_completed_chunk`, and the per-chunk guard asserts the chunk
     * being written is exactly the next one. Two workers cannot interleave chunks,
     * and a resumed run cannot re-apply a chunk it already committed.
     *
     * @return array{inserted:int,updated:int,skipped:int,blocked:int,failed:int}
     */
    private function applyAccounts(
        AccountImportBatch $batch,
        string $path,
        int $rowCount,
        SmartImportScope $scope,
        User $actor,
        string $claimId,
        DuplicateRowIndex $duplicates,
    ): array {
        $interval = max(1, (int) config('accounts.smart_import.progress_interval'));
        $resumeAfter = (int) $batch->last_completed_chunk;
        $blocked = 0;
        $failed = 0;
        $processed = 0;
        $lastReported = 0;
        $chunkNumber = 0;

        // One allocator for the whole run, because an allocation order is only
        // unique within its bucket and two chunks can name the same bucket. It
        // reloads each bucket's ceiling from the database on first use, so a
        // resumed run counts on from what the committed chunks already wrote.

        foreach ($this->chunksOf($path, $duplicates) as $chunk) {
            $chunkNumber++;

            // Chunks already committed are skipped, not re-read into a decision.
            // Boundaries come from SmartImportRowStream and the file's hash was
            // verified above, so chunk N is the same chunk N this run as last.
            if ($chunkNumber <= $resumeAfter) {
                $processed += count($chunk);

                continue;
            }

            $chunkOutcome = DB::transaction(function () use ($batch, $chunk, $chunkNumber, $scope, $actor, $claimId): array {
                $locked = AccountImportBatch::query()->lockForUpdate()->find($batch->id);
                if ($locked === null
                    || $locked->status !== 'processing'
                    || ! hash_equals((string) $locked->processing_claim_id, $claimId)
                    || (int) $locked->last_completed_chunk !== $chunkNumber - 1) {
                    throw new RuntimeException('smart_import_progress_conflict');
                }

                $counts = $this->writeChunk($locked, $chunk, $scope, $actor);

                $locked->forceFill([
                    'last_completed_chunk' => $chunkNumber,
                    'inserted_count' => (int) $locked->inserted_count + $counts['inserted'],
                    'updated_count' => (int) $locked->updated_count + $counts['updated'],
                    // No column exists for blocked or failed, so they fold into
                    // `skipped_count` for persistence and are reported separately
                    // in `result_summary`, which is where the detail belongs.
                    'skipped_count' => (int) $locked->skipped_count
                        + $counts['skipped'] + $counts['blocked'] + $counts['failed'],
                ])->save();

                return ['blocked' => $counts['blocked'], 'failed' => $counts['failed']];
            }, 3);

            $blocked += $chunkOutcome['blocked'];
            $failed += $chunkOutcome['failed'];
            $processed += count($chunk);

            // A heartbeat, so a long run is observable instead of silent. Rate
            // limited by row count so a 10,000-row file does not write 10,000
            // audit entries.
            if ($processed - $lastReported >= $interval) {
                $lastReported = $processed;
                $this->audit->success('accounts', 'smart_import.accounts_progress', $actor, [
                    'batch_reference' => $batch->reference,
                    'processed' => $processed,
                    'total' => $rowCount,
                    'completed_chunks' => $chunkNumber,
                ]);
            }
        }

        $batch->refresh();

        return [
            'inserted' => (int) $batch->inserted_count,
            'updated' => (int) $batch->updated_count,
            'skipped' => (int) $batch->skipped_count - $blocked - $failed,
            'blocked' => $blocked,
            'failed' => $failed,
        ];
    }

    /**
     * @param  list<array<string,mixed>>  $chunk
     * @return array{inserted:int,updated:int,skipped:int,blocked:int,failed:int}
     */
    private function writeChunk(
        AccountImportBatch $batch,
        array $chunk,
        SmartImportScope $scope,
        User $actor,
    ): array {
        $numbers = array_values(array_filter(array_map(
            static fn (array $row): string => (string) ($row['account_number'] ?? ''),
            $chunk,
        )));

        $existing = $numbers === []
            ? collect()
            : StarlinkAccount::query()
                ->whereIn('account_number', $numbers)
                ->with('activeActivationJob:id,starlink_account_id')
                ->lockForUpdate()
                ->get()
                ->keyBy('account_number');

        // Resolve against the hierarchy as it now stands, including whatever
        // stage 2 created — and against the accounts, because a blank cell means
        // "keep what this account has". One bulk fetch per level for the chunk.
        $this->hierarchy->prime($chunk, $existing);

        $counts = ['inserted' => 0, 'updated' => 0, 'skipped' => 0, 'blocked' => 0, 'failed' => 0];

        foreach ($chunk as $row) {
            $number = (string) ($row['account_number'] ?? '');
            if ($number === '') {
                $counts['blocked']++;

                continue;
            }

            /*
             * The account this row would write, if it already exists, must be
             * one this actor can SEE.
             *
             * The rows are selected from the file's own `account_number` cells
             * by an unscoped `whereIn` above — necessarily, because the lock and
             * the uniqueness check need the real row. Confinement therefore
             * rested entirely on the hierarchy resolver comparing the account's
             * CURRENT classification against the actor's, and an account with
             * `classification_id IS NULL` passes that comparison: there is
             * nothing to disagree with. A scoped importer could name any
             * unclassified account number and have it written and re-filed into
             * their own branch.
             *
             * `ExcelAccountSyncService::writeRow()` already runs every locked
             * account through exactly this query and refuses with
             * `account_outside_scope`; this is the same authority, on the other
             * writer. An account that does NOT exist yet is unaffected — the
             * guard is about rows somebody else may own, and a number nobody
             * holds is the ordinary insert this feature exists for.
             */
            $current = $existing->get($number);
            if ($current !== null && ! $this->actorMaySee($current, $actor)) {
                $counts['blocked']++;

                continue;
            }

            // Re-resolved per row at write time. A row the preview called ready
            // can be blocked now — the grant that allowed it may be gone.
            $resolution = $this->hierarchy->resolve($row, $scope, $current);
            if ($resolution->isBlocked() || ! $resolution->isFullyResolved()) {
                $counts['blocked']++;

                continue;
            }

            // Each row gets its own savepoint inside the chunk transaction. A
            // nested DB::transaction() issues SAVEPOINT rather than BEGIN, so a
            // row that throws rolls back to its own savepoint and its neighbours
            // stay. Without this, one unexpected error on row 2 would discard the
            // 199 rows around it — the chunk is a batching decision, and it must
            // not become a shared failure domain.
            // One pass per row. The retry that used to live here served the
            // allocation-order race, and the orders retired with the queue —
            // nothing an import writes contends on a per-bucket position any
            // more. The loop shape stays because three catch arms exit it in
            // three different ways.
            for ($attempt = 1; ; $attempt++) {
                try {
                    $outcome = DB::transaction(fn (): string => $this->writeRow(
                        $batch, $row, $resolution, $existing->get($number), $number, $scope, $actor,
                    ));
                    $counts[$outcome]++;

                    break;
                } catch (DeadlockException $e) {
                    // Deliberately not handled here. A deadlock rolls back the
                    // whole transaction, not just this row's savepoint, so
                    // "count the row as failed and carry on" would carry on
                    // inside a transaction the server has already discarded —
                    // and every remaining row in the chunk would fail with it.
                    //
                    // The chunk transaction is opened with three attempts for
                    // exactly this, and rethrowing is what lets it use them. The
                    // per-row catch below was swallowing deadlocks before it
                    // could, which is how a second concurrent import lost a
                    // whole chunk. Found by the MySQL concurrency suite, and
                    // only with the tests running in sequence — alone, the
                    // timing never produced one.
                    throw $e;
                } catch (SmartImportRowRefused) {
                    // The domain said no — an activated account the file tried
                    // to return to the inventory, or a queue this account
                    // cannot join. Its savepoint has already unwound, so the
                    // row is untouched rather than half written.
                    //
                    // Counted as blocked and not failed, because nothing went
                    // wrong: the rule worked. `failed` is for the unexpected,
                    // and putting a business refusal there would send somebody
                    // looking for a bug that is not present. The reason is
                    // already recorded per code in `$serviceStatusRefused`.
                    $counts['blocked']++;

                    break;
                } catch (Throwable $e) {
                    // The row left nothing behind: no account, no journal entry.
                    // It is counted and the chunk carries on.
                    $counts['failed']++;

                    break;
                }
            }
        }

        return $counts;
    }

    /**
     * Writes exactly one account, inside its own savepoint.
     *
     * Returns what it did rather than mutating a counter, so the caller only
     * counts a row whose savepoint actually committed. A counter incremented in
     * here would survive the rollback that discarded the write.
     *
     * @param  array<string,mixed>  $row
     * @return 'inserted'|'updated'|'skipped'
     *
     * @throws SmartImportRowRefused when the domain refuses the row's service-status transition
     */
    /**
     * The single authority for "may this person touch this row".
     *
     * Deliberately the same query the web list, the export and the lookup bot
     * use, rather than a second rule that could drift from them. A caller with
     * `view.all` is returned everything, so an administrator import is
     * unaffected.
     */
    private function actorMaySee(StarlinkAccount $account, User $actor): bool
    {
        return $this->scopes
            ->apply(StarlinkAccount::query()->whereKey($account->id), $actor)
            ->exists();
    }

    private function writeRow(
        AccountImportBatch $batch,
        array $row,
        HierarchyResolution $resolution,
        ?StarlinkAccount $current,
        string $number,
        SmartImportScope $scope,
        User $actor,
    ): string {
        // Hierarchy comes from the resolver, never from the row. Notes come from
        // the row only if this actor may write them — the same permission the
        // account page demands, re-read here rather than trusted from the preview.
        $fields = AccountRowDiff::fieldsFor($row, $resolution, $scope->canWriteNotes, $scope->canWriteSensitive);

        /*
         * V2: no column a file carries moves allocation machinery any more.
         * The retired `حالة خدمة المخزون` cell is accepted by the reader for
         * compatibility with yesterday's files and counted as ignored, so an
         * operator who still sends it learns it stopped meaning anything.
         */
        if (trim((string) ($row['inventory_service_status'] ?? '')) !== '') {
            $this->machineColumnIgnored++;
        }
        unset($fields['inventory_service_status']);

        if ($current === null) {
            /*
             * Quiet, for the historical reason the comment on the old mirror
             * documented: `StarlinkAccount::booted()` once reinterpreted a
             * status word as an allocation instruction. The mirror is gone,
             * but the import still writes exactly what it decided and nothing
             * a model event might add.
             */ $account = new StarlinkAccount;

            /*
             * A new account arrives at `جاهز للتفعيل` by transition, not by insert.
             *
             * Written straight into the row it would be stored as reserved with
             * no queue position, and the transition afterwards would see a
             * status that had not changed and do nothing — the account would
             * read as inventory and be invisible to the allocator, which is the
             * exact defect this path exists to close. So the word is held back,
             * the account is created without it, and the domain service moves it
             * in.
             */
            $transition = ServiceStatus::match($fields['service_status'] ?? null) === ServiceStatus::ReadyForActivation
                ? (string) $fields['service_status']
                : null;
            if ($transition !== null) {
                unset($fields['service_status']);
            }

            // `+` keeps whatever the plan already decided: an inserted row that
            // named an inventory status arrives with its allocation set, and one
            // that did not falls back to disabled, which is where a new account
            // with nothing said about it belongs.
            $account->forceFill($fields + [
                'account_number' => $number,
                'allocation_status' => AllocationStatus::Disabled->value,
                'availability_status' => 'available',
                'is_active' => true,
                'origin' => 'levant_link_import',
                'source_reference' => $batch->reference,
                'created_by_user_id' => $batch->actor_user_id,
                'updated_by_user_id' => $batch->actor_user_id,
            ])->saveQuietly();

            if ($transition !== null) {
                try {
                    $this->serviceStatus->applyLocked($actor, $account, $transition);
                } catch (InvalidArgumentException $e) {
                    $reason = $e->getMessage();
                    $this->serviceStatusRefused[$reason] = ($this->serviceStatusRefused[$reason] ?? 0) + 1;

                    throw new SmartImportRowRefused($reason);
                }
            }

            $this->journal($batch, AccountImportJournalEntry::OP_INSERTED, $account, null);
            $this->countWithheld($scope->withheldBy($row));

            return 'inserted';
        }

        if ($batch->mode === AccountImportBatch::MODE_INSERT_ONLY) {
            return 'skipped';
        }

        // An account the workflow holds loses the columns the workflow owns, not
        // the whole row. `ActivationOwnedAccountFields` says which and why; the reasons
        // travel back to the caller so the result can name what was withheld
        // rather than reporting a quiet full success.
        $withheld = ActivationOwnedAccountFields::strip($fields, $current);
        $fields = $withheld['fields'];
        foreach ($withheld['reasons'] as $reason) {
            $this->withheld[$reason] = ($this->withheld[$reason] ?? 0) + 1;
        }

        /*
         * `محجوز` is a domain transition, not a column write.
         *
         * The word means "this device is in the activation inventory", so
         * writing it without moving the queue produces an account that displays
         * as reserved and cannot be allocated — stock that looks present and
         * never issues. Equally, taking it away has to release the queue slot.
         *
         * Handed to `ServiceStatusTransitionService`, which is the service the
         * account form uses: same blockers, same audit row, same lock. The
         * import states a business intent; the pool rules (no serial, no
         * history, no active job) decide, exactly as they do on the web.
         */
        $transition = $this->reservedTransition($fields, $current);
        if ($transition !== null) {
            // The column belongs to the service from here on.
            unset($fields['service_status']);
        }

        // Capture only what actually changes, so a rollback restores precisely
        // those columns and nothing else. Same helper the preview uses to decide
        // whether to call this row an update or unchanged.
        $before = AccountRowDiff::changes($fields, $current);
        if ($before === [] && $transition === null) {
            $this->countWithheld($scope->withheldBy($row));

            return 'skipped';
        }

        if ($before !== []) {
            // Quiet for the same reason as the insert above.
            $current->forceFill($fields + ['updated_by_user_id' => $batch->actor_user_id])->saveQuietly();
        }

        if ($transition !== null) {
            /*
             * After the ordinary columns, deliberately. `enqueueBlockers()`
             * reads `classification_id` and `device_type`, and a row that sets
             * one of those in the same breath as `محجوز` must be judged on the
             * values it is establishing, not the ones it is replacing.
             */
            try {
                $this->serviceStatus->applyLocked($actor, $current, $transition);
            } catch (InvalidArgumentException $e) {
                // The domain refused: activated, reserved, an active job, or a
                // queue the account cannot join. Reported and rolled back with
                // its savepoint, so the row is untouched rather than half
                // applied.
                $reason = $e->getMessage();
                $this->serviceStatusRefused[$reason] = ($this->serviceStatusRefused[$reason] ?? 0) + 1;

                throw new SmartImportRowRefused($reason);
            }
        }

        $this->journal($batch, AccountImportJournalEntry::OP_UPDATED, $current, $before);
        $this->countWithheld($scope->withheldBy($row));

        return 'updated';
    }

    /**
     * Columns the actor's permissions kept out of a row that applied.
     *
     * The same reasons, from the same `SmartImportScope::withheldBy()`, that
     * the preview counted for that row — so the result says what the preview
     * warned about instead of reporting a quiet full success. Counted only
     * once the row has gone through: a refused row is reported as refused.
     *
     * @param  list<string>  $reasons
     */
    private function countWithheld(array $reasons): void
    {
        foreach ($reasons as $reason) {
            $this->withheld[$reason] = ($this->withheld[$reason] ?? 0) + 1;
        }
    }

    /**
     * The service status to hand the domain service, or null for an ordinary write.
     *
     * Delegated rather than decided here. The rule — which changes are the
     * allocation queue's business — belongs to the service that owns the queue,
     * and the preview asks the same method so the two can never disagree about
     * which rows will be judged.
     *
     * @param  array<string,mixed>  $fields
     */
    private function reservedTransition(array $fields, ?StarlinkAccount $current): ?string
    {
        return $this->serviceStatus->transitionTargetFor($current, $fields);
    }

    // -- Stage 4: finalize ---------------------------------------------------

    /**
     * @param  array{classifications:int,entities:int,distribution_places:int}  $created
     * @param  array{inserted:int,updated:int,skipped:int,blocked:int,failed:int}  $counts
     * @return array<string,mixed>
     */
    private function finalize(
        AccountImportBatch $batch,
        User $actor,
        string $claimId,
        array $created,
        array $counts,
    ): array {
        // `partial`, not `partially_completed`: the column is string(16) and the
        // longer word would be silently truncated on MySQL. The audit event keeps
        // the full name.
        // A failed row is as much a reason to call the run partial as a blocked
        // one: in both cases the file was not fully applied, and reporting
        // `completed` would tell the operator something untrue.
        $status = ($counts['blocked'] + $counts['failed']) > 0 ? 'partial' : 'completed';

        $result = [
            'hierarchy' => $created,
            'accounts' => $counts,
            'status' => $status,
        ] + ($this->withheld === [] ? [] : ['withheld' => $this->withheld])
          + ($this->machineColumnIgnored === 0 ? [] : ['machine_column_ignored' => $this->machineColumnIgnored])
          + ($this->serviceStatusRefused === [] ? [] : ['service_status_refused' => $this->serviceStatusRefused]);

        DB::transaction(function () use ($batch, $claimId, $result, $status): void {
            $locked = AccountImportBatch::query()->lockForUpdate()->find($batch->id);
            if ($locked === null
                || $locked->status !== 'processing'
                || ! hash_equals((string) $locked->processing_claim_id, $claimId)) {
                throw new RuntimeException('smart_import_completion_conflict');
            }
            $locked->forceFill([
                'status' => $status,
                'completed_at' => now(),
                'processing_claim_id' => null,
                'result_summary' => $result,
                'rollback_expires_at' => now()->addDays((int) config('accounts.import.rollback_retention_days')),
            ])->save();
        }, 3);

        $this->audit->success(
            'accounts',
            $status === 'partial' ? 'smart_import.partially_completed' : 'smart_import.completed',
            $actor,
            [
                'batch_reference' => $batch->reference,
                'mode' => $batch->mode,
                'result' => $result,
            ],
        );

        return $result;
    }

    /**
     * Refuses an apply that would exceed the per-actor or global ceiling.
     *
     * Counts only *live* claims. A batch stranded in `processing` by a crashed
     * worker is excluded once it passes the processing timeout — otherwise one
     * crash would lock its owner out of importing permanently, and the operator
     * would have no way to clear it themselves.
     *
     * Read from the database rather than a cache: the batch table is already the
     * authority on what is running, so there is no second source to disagree with
     * it and nothing to fail open when a cache is unavailable.
     */
    private function assertConcurrencyBudget(AccountImportBatch $batch, User $actor): void
    {
        $cutoff = now()->subMinutes(max(1, (int) config('accounts.import.processing_timeout_minutes')));

        $live = AccountImportBatch::query()
            ->where('status', 'processing')
            ->where('processing_started_at', '>', $cutoff)
            // The batch being applied is not competition with itself. A retry of a
            // batch whose own claim went stale must still be allowed through.
            ->where('id', '!=', $batch->getKey());

        $perActor = (int) config('accounts.smart_import.max_active_applies_per_actor');
        if ($perActor > 0) {
            $mine = (clone $live)->where('actor_user_id', $actor->getKey())->count();
            if ($mine >= $perActor) {
                $this->audit->denied('accounts', 'smart_import.apply_denied', $actor, [
                    'batch_reference' => $batch->reference,
                    'reason' => self::ERR_ACTOR_BUSY,
                    'active' => $mine,
                ]);
                throw new InvalidArgumentException(self::ERR_ACTOR_BUSY);
            }
        }

        $global = (int) config('accounts.smart_import.max_active_applies_global');
        if ($global > 0) {
            $running = (clone $live)->count();
            if ($running >= $global) {
                $this->audit->denied('accounts', 'smart_import.apply_denied', $actor, [
                    'batch_reference' => $batch->reference,
                    'reason' => self::ERR_SYSTEM_BUSY,
                    'active' => $running,
                ]);
                throw new InvalidArgumentException(self::ERR_SYSTEM_BUSY);
            }
        }
    }

    // -- Helpers -------------------------------------------------------------

    /**
     * A Place with this name that is already reachable inside this Classification.
     *
     * Reachable means either the Place was created under one of the
     * Classification's Entities, or an active assignment links it to one. Both,
     * because `distribution_places.entity_id` is only where a Place started:
     * reading it alone would miss a shared depot and create a second copy, and
     * reading only the assignments would miss a Place from before sharing
     * existed. The backfill gave every older Place a link to its own Entity, so
     * in practice the two agree — this stays correct if one of them lapses.
     *
     * Stated plainly: **no test distinguishes the assignment half of this
     * query.** It is only reached for a Place the resolver just proposed, and
     * the resolver decides reachability the same way from the same data
     * milliseconds earlier — so a Place it could not reach is one this cannot
     * reach either, except in a window narrower than a test can open. It is kept
     * as a second, independent check at the write point for the same reason the
     * `canCreatePlaces` checks below are: so a future change to how the plan is
     * built fails closed rather than quietly creating duplicates.
     */
    private function placeInClassification(int $classificationId, string $normalized): ?int
    {
        $place = DistributionPlace::query()
            ->where('name_normalized', $normalized)
            ->where(function ($query) use ($classificationId): void {
                $query->whereIn(
                    'entity_id',
                    Entity::query()->select('id')->where('classification_id', $classificationId),
                )->orWhereIn(
                    'id',
                    EntityDistributionPlaceAssignment::query()
                        ->select('distribution_place_id')
                        ->where('is_active', true)
                        ->whereIn(
                            'entity_id',
                            Entity::query()->select('id')->where('classification_id', $classificationId),
                        ),
                );
            })
            ->orderBy('id')
            ->first(['id']);

        return $place === null ? null : (int) $place->id;
    }

    /**
     * Make sure this Entity may use this Place. Returns whether anything changed.
     *
     * A retired link comes back rather than being duplicated: the pair is unique
     * and a relationship returning is the same relationship. Same rule as
     * `EntityPlaceAssignmentService::link()`, which is the interactive path.
     */
    private function linkPlace(int $entityId, int $placeId, User $actor): bool
    {
        $existing = EntityDistributionPlaceAssignment::query()
            ->where('entity_id', $entityId)
            ->where('distribution_place_id', $placeId)
            ->lockForUpdate()
            ->first();

        if ($existing !== null) {
            if ($existing->is_active) {
                return false;
            }
            $existing->forceFill(['is_active' => true])->save();

            return true;
        }

        $assignment = new EntityDistributionPlaceAssignment;
        $assignment->forceFill([
            'entity_id' => $entityId,
            'distribution_place_id' => $placeId,
            'is_active' => true,
            'created_by_user_id' => $actor->getKey(),
        ])->save();

        return true;
    }

    /**
     * Yields chunks of normalised rows, one bounded window at a time.
     *
     * Rows the reader refused are dropped here rather than counted: the preview
     * already reported and reasoned them, and this stage decides about rows it can
     * actually write. Chunk boundaries still come from the file, so they stay
     * identical between the two stages and between runs.
     *
     * @return \Generator<int, list<array<string,mixed>>>
     */
    private function chunksOf(string $path, DuplicateRowIndex $duplicates): \Generator
    {
        $maxRows = (int) config('accounts.smart_import.max_rows');
        $chunkSize = max(1, (int) config('accounts.smart_import.chunk_size'));

        foreach ($this->stream->chunks($path, $maxRows, $chunkSize) as $outcomes) {
            $rows = [];
            foreach ($outcomes as $outcome) {
                $row = $outcome['row'];
                if ($row === null) {
                    continue;
                }

                $number = (string) ($row['account_number'] ?? '');
                $status = $duplicates->statusOf($number);

                // The same verdict the preview reached, from the same file. A
                // repeat that says exactly what an earlier row said is written
                // once; two rows that disagree are written zero times, because
                // choosing between them is a decision nothing here may make.
                if ($status === DuplicateRowIndex::CONFLICTING) {
                    continue;
                }
                if ($status === DuplicateRowIndex::IDENTICAL
                    && ! $duplicates->isPlannedOccurrence($number, (int) ($row['row'] ?? 0))) {
                    continue;
                }

                $rows[] = $row;
            }
            if ($rows !== []) {
                yield $rows;
            }
        }
    }

    /**
     * The accounts a chunk names, read without a lock.
     *
     * Stage 2 needs them because a blank hierarchy cell resolves to what the
     * account already has, so the plan cannot be built without knowing that.
     * Stage 3 re-reads the same rows under `lockForUpdate` before writing.
     *
     * @param  list<array<string,mixed>>  $chunk
     * @return array<string,StarlinkAccount>
     */
    private function matchedAccounts(array $chunk): array
    {
        $numbers = array_values(array_filter(array_map(
            static fn (array $row): string => (string) ($row['account_number'] ?? ''),
            $chunk,
        )));
        if ($numbers === []) {
            return [];
        }

        return StarlinkAccount::query()
            ->whereIn('account_number', $numbers)
            ->get(['id', 'account_number', 'classification_id', 'entity_id', 'distribution_place_id'])
            ->keyBy('account_number')
            ->all();
    }

    /** Counts writable rows without keeping any of them. */
    private function countRows(string $path, DuplicateRowIndex $duplicates): int
    {
        $total = 0;
        foreach ($this->chunksOf($path, $duplicates) as $chunk) {
            $total += count($chunk);
        }

        return $total;
    }

    private function normalized(string $name): string
    {
        $normalized = NormalizedName::from($name)?->normalized;
        if ($normalized === null || $normalized === '') {
            throw new RuntimeException('smart_import_unnormalisable_name');
        }

        return $normalized;
    }

    /**
     * Reasons rows had columns withheld, counted for the result summary.
     *
     * Instance state rather than a return value threaded through five frames.
     * It is reset at the start of every apply — a service resolved from the
     * container can outlive one run, and a counter that does not reset would
     * report the previous import's withholdings as this one's.
     *
     * @var array<string,int>
     */
    private array $withheld = [];

    /**
     * Why rows carrying غير فعال did not reach the queue, counted per reason.
     *
     * Reset per run for the same reason `$withheld` is: a container-resolved
     * service can outlive one apply, and a counter that carries over would
     * report the previous import's problems as this one's.
     *
     * @var array<string,int>
     */

    /**
     * Rows the canonical service-status transition refused, counted per reason.
     *
     * Separate from `$allocationBlocked` on purpose. That one counts rows whose
     * file asked for the queue and could not have it; this one counts rows the
     * DOMAIN refused - an activated account cannot be handed back to the
     * inventory by a spreadsheet, and the refusal comes from the same service
     * the account form uses. Merging them would report a business refusal as a
     * data gap.
     *
     * @var array<string,int>
     */
    private array $serviceStatusRefused = [];

    private int $machineColumnIgnored = 0;

    /** @param array<string,mixed>|null $before */
    private function journal(
        AccountImportBatch $batch,
        string $operation,
        StarlinkAccount $account,
        ?array $before,
    ): void {
        $entry = new AccountImportJournalEntry;
        $entry->forceFill([
            'batch_id' => $batch->id,
            'account_number' => $account->account_number,
            'starlink_account_id' => $account->id,
            'operation' => $operation,
            'previous_state' => $before,
        ])->save();
    }

    /** @return array<string,mixed> */
    private function storedResult(AccountImportBatch $batch): array
    {
        return is_array($batch->result_summary) ? $batch->result_summary : [
            'hierarchy' => ['classifications' => 0, 'entities' => 0, 'distribution_places' => 0],
            'accounts' => [
                'inserted' => (int) $batch->inserted_count,
                'updated' => (int) $batch->updated_count,
                'skipped' => (int) $batch->skipped_count,
                'blocked' => 0,
                'failed' => 0,
            ],
            'status' => $batch->status,
        ];
    }
}
