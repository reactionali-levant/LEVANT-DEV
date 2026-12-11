<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\Claim;

use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\IntakeAuthorizationService;
use App\Platform\Audit\AuditLogger;
use Illuminate\Support\Facades\DB;

/**
 * «📌 حجز الطلب»: the first eligible Operator to claim an unowned request owns
 * it (owner, 2026-10-22).
 *
 * When several Operators serve a request's Classification it is filed with no
 * owner (`IntakeRoutingService::autoOwnerFor()`) and offered to each of them.
 * Nobody may work it until somebody claims it, and then only the claimant may
 * (`IntakeAuthorizationService::operatorMayWork()`).
 *
 * ## One winner, under the row lock
 *
 * Two Operators can press at the same instant. The request row is locked and
 * every condition — the owner above all — is read under that lock, so the
 * second press waits for the first to commit, then finds the request owned and
 * is told so; it is never a silent last-write-wins. The lock is the one
 * guard: `MySqlRequestClaimConcurrencyTest` races two processes against it.
 *
 * ## What may be claimed
 *
 * Operator work that an Operator may act on right now
 * (`IntakeSubmission::isOperatorActionable()`: pending, approved or needing no
 * approval, not with the supplier). Never a New Activation, never a request
 * awaiting or refused by its Supervisor, never a finished one. The claimant
 * must be an active Operator with a usable user who holds the request's
 * Classification, read live.
 *
 * Claiming decides who works a formal request. It never changes where the
 * customer's support conversations are relayed (`relayDestinationsFor()`).
 *
 * After a successful claim the other Operators' cards are retired
 * (`RequestOfferCards`) — after the commit, and never as authorization: a card
 * left behind is refused here when pressed.
 */
final readonly class RequestClaimService
{
    public const CLAIMED = 'claimed';

    public const ALREADY_YOURS = 'already_yours';

    public const TAKEN = 'taken';

    public const NOT_CLAIMABLE = 'not_claimable';

    public const FORBIDDEN = 'forbidden';

    public function __construct(
        private IntakeAuthorizationService $authorization,
        private AuditLogger $audit,
        private RequestOfferCards $cards,
    ) {}

    /** @return array{outcome:string, submission:?IntakeSubmission} */
    public function claim(IntakeOperator $operator, int $submissionId): array
    {
        $result = DB::transaction(function () use ($operator, $submissionId): array {
            $locked = IntakeSubmission::query()->lockForUpdate()->find($submissionId);

            // `operatorCanManage()` refuses a missing or disabled user and a
            // revoked Classification; `is_active` is asked too because it
            // admits an administrator's Operator row switched off.
            if ($locked === null
                || ! $operator->is_active
                || ! $this->authorization->operatorCanManage($operator, $locked)) {
                return ['outcome' => self::FORBIDDEN, 'submission' => null];
            }

            if ($locked->owner_operator_id !== null) {
                if ((int) $locked->owner_operator_id === (int) $operator->id) {
                    return ['outcome' => self::ALREADY_YOURS, 'submission' => $locked];
                }

                $this->audit->denied('starlink-intake', 'intake.request.claim_refused', $operator->user, [
                    'submission_id' => (int) $locked->id,
                    'reference' => $locked->reference,
                    'classification_id' => $locked->classification_id,
                    'operator_id' => (int) $operator->id,
                    'owner_operator_id' => (int) $locked->owner_operator_id,
                    'reason' => 'already_claimed',
                ]);

                return ['outcome' => self::TAKEN, 'submission' => $locked];
            }

            if (! $locked->isOperatorActionable()) {
                return ['outcome' => self::NOT_CLAIMABLE, 'submission' => $locked];
            }

            $locked->forceFill(['owner_operator_id' => $operator->id])->save();

            $this->audit->success('starlink-intake', 'intake.request.claimed', $operator->user, [
                'submission_id' => (int) $locked->id,
                'reference' => $locked->reference,
                'classification_id' => $locked->classification_id,
                'operator_id' => (int) $operator->id,
            ]);

            return ['outcome' => self::CLAIMED, 'submission' => $locked->fresh()];
        });

        // After the commit: the request is the claimant's whatever happens to
        // the cards, and a card left behind is inert.
        if (in_array($result['outcome'], [self::CLAIMED, self::ALREADY_YOURS], true) && $result['submission'] !== null) {
            $this->cards->settleAfterClaim($result['submission'], $operator);
        }

        return $result;
    }
}
