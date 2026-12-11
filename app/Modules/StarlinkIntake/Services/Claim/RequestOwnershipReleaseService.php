<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\Claim;

use App\Models\User;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Platform\Audit\AuditLogger;
use Illuminate\Support\Facades\DB;

/**
 * An Operator who may no longer work a request stops owning it (owner,
 * 2026-10-22).
 *
 * Ownership is explicit since requests are claimed, and a claimed request must
 * not be stranded with somebody who cannot act on it — switched off, removed,
 * their user disabled, or no longer assigned the request's Classification. So
 * their PENDING Operator-work requests (in those Classifications, or all of
 * them) go back to having no owner and are offered to the Operators still
 * serving the Classification, to claim. Nobody is picked for them: with one
 * Operator left, that Operator claims it like anybody else; with none, it stays
 * visibly unowned for an administrator.
 *
 * Finished requests are never touched — their owner is history. Each release
 * is audited per request.
 */
final readonly class RequestOwnershipReleaseService
{
    public const REASON_OPERATOR_INACTIVE = 'operator_inactive';

    public const REASON_OPERATOR_REMOVED = 'operator_removed';

    public const REASON_USER_DISABLED = 'user_disabled';

    public const REASON_ASSIGNMENT_REVOKED = 'assignment_revoked';

    /** Found holding a request they may no longer act on — data from before the release hooks, or drift. */
    public const REASON_OWNER_INELIGIBLE = 'owner_ineligible';

    public function __construct(
        private AuditLogger $audit,
        private RequestOfferCards $cards,
    ) {}

    /**
     * @param  list<int>|null  $classificationIds  only these Classifications, or all
     * @param  bool  $offer  false when the caller sends the cards itself, as
     *                       `OperatorBotService` does for the request it is announcing
     * @return list<int> the released submission ids
     */
    public function release(IntakeOperator $operator, ?array $classificationIds, string $reason, ?User $actor, bool $offer = true): array
    {
        if ($classificationIds === []) {
            return [];
        }

        /*
         * The candidates are read without a lock, then each request is locked
         * by its key, in id order, and checked again under that lock. A
         * locking read through the owner index took next-key locks that an
         * owner completing one of those requests needed for its own update,
         * while waiting for the row lock the completion held: the two
         * deadlocked on MySQL (`MySqlRequestClaimConcurrencyTest`). A key
         * lock is the lock every other writer of a request takes. Retried on
         * a deadlock, like the other request writers.
         */
        $candidates = IntakeSubmission::query()
            ->operatorWork()
            ->where('owner_operator_id', $operator->id)
            ->where('status', IntakeSubmission::STATUS_PENDING)
            ->when($classificationIds !== null, fn ($q) => $q->whereIn('classification_id', $classificationIds))
            ->orderBy('id')
            ->pluck('id')
            ->map(static fn ($id): int => (int) $id)
            ->all();
        if ($candidates === []) {
            return [];
        }

        $released = DB::transaction(function () use ($operator, $candidates, $classificationIds, $reason, $actor): array {
            $ids = [];
            foreach ($candidates as $candidateId) {
                $submission = IntakeSubmission::query()->whereKey($candidateId)->lockForUpdate()->first();
                // Still theirs, still open, still in scope — under the lock: a
                // completion or a claim that got there first is not undone.
                if ($submission === null
                    || (int) $submission->owner_operator_id !== (int) $operator->id
                    || $submission->status !== IntakeSubmission::STATUS_PENDING
                    || ! IntakeSubmission::isOperatorWork((string) $submission->command)
                    || ($classificationIds !== null && ! in_array((int) $submission->classification_id, array_map(intval(...), $classificationIds), true))) {
                    continue;
                }

                $submission->forceFill(['owner_operator_id' => null])->save();

                $this->audit->success('starlink-intake', 'intake.request.ownership_released', $actor, [
                    'submission_id' => (int) $submission->id,
                    'reference' => $submission->reference,
                    'classification_id' => $submission->classification_id,
                    'previous_operator_id' => (int) $operator->id,
                    'reason' => $reason,
                ]);
                $ids[] = (int) $submission->id;
            }

            return $ids;
        }, 3);

        // After the commit: offered to whoever may claim it now — only what an
        // Operator could act on; a request still awaiting its Supervisor is
        // offered when it is approved, as any other.
        foreach ($offer ? $released : [] as $id) {
            $submission = IntakeSubmission::query()->find($id);
            if ($submission !== null && $submission->isOperatorActionable()) {
                $this->cards->offerToEligible($submission, except: [(int) $operator->id]);
            }
        }

        return $released;
    }
}
