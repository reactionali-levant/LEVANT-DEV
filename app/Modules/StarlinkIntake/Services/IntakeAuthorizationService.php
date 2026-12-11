<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services;

use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;

final readonly class IntakeAuthorizationService
{
    public function __construct(private OperatorHierarchyScopeResolver $scope) {}

    /**
     * Whether this operator may act on this submission right now.
     *
     * ## The classification is the authority; the owner column is not
     *
     * `owner_operator_id` records who a request was ROUTED to. It used to be
     * accepted as authorisation as well — `holds the classification OR owns the
     * row` — which made it a stale child row that survived its parent's
     * revocation: an operator removed from a Classification kept approve,
     * reject and close on every request of that Classification already sitting
     * in their queue, and the administrator who removed them saw the pivot row
     * genuinely disappear.
     *
     * So a classified submission is now decided by the assignment alone, read
     * live through the one resolver every other operator surface reads.
     *
     * ## Held, not active
     *
     * Deliberately `holdsClassification()` and not `canAccessClassification()`.
     * Deactivating a branch stops new requests being FILED into it; it must not
     * strand the requests already inside it with nobody able to close them. The
     * half the two share is the half that matters here — a revoked assignment
     * fails both.
     *
     * ## The owner fallback survives for exactly one case
     *
     * A submission with no `classification_id` — a historical row from before
     * routing existed — has nothing to check against. The owner column is its
     * only handle, and refusing it would make those rows unmanageable by anyone
     * but an admin.
     */
    public function operatorCanManage(IntakeOperator $operator, IntakeSubmission $submission): bool
    {
        $operator->loadMissing('user');

        if ($operator->user === null || $operator->user->disabled_at !== null) {
            return false;
        }

        if ($operator->user->is_admin) {
            return true;
        }

        if (! $operator->is_active) {
            return false;
        }

        if ($submission->classification_id !== null) {
            return $this->scope->holdsClassification($operator->user, (int) $submission->classification_id);
        }

        return $submission->owner_operator_id === $operator->id;
    }

    /**
     * Whether this operator may WORK this submission right now — complete it,
     * convert it, hand it to the supplier, add a note.
     *
     * The request must be theirs (`owner_operator_id`) AND they must still
     * hold its Classification (`operatorCanManage()`, read live). Both halves,
     * always:
     *
     * - The owner column alone is not authority — the revocation protection
     *   above. An Operator who lost the Classification works nothing in it.
     * - The Classification alone is not enough any more (owner, 2026-10-22).
     *   Where several Operators serve one Classification a request is claimed
     *   («📌 حجز الطلب») and is then that Operator's; the others hold the
     *   Classification and still may not act on it. An unclaimed request
     *   (`owner_operator_id` null) is nobody's work until it is claimed
     *   (`RequestClaimService`). An administrator's operator row claims like
     *   anybody else.
     */
    public function operatorMayWork(IntakeOperator $operator, IntakeSubmission $submission): bool
    {
        return $submission->owner_operator_id !== null
            && (int) $submission->owner_operator_id === (int) $operator->id
            && $this->operatorCanManage($operator, $submission);
    }
}
