<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\EntityBound;

use App\Modules\StarlinkIntake\Models\IntakeSubmission;

/**
 * May this initiator settle this request themselves — commit their own gated
 * request without a Supervisor's card, or choose their own New Activation's
 * package?
 *
 * A Classification Supervisor has nobody above them in the Classification
 * they supervise, and an Operator is trusted inside the Classifications they
 * serve; that is the whole reason their own requests skip the rota. Both were
 * true of every request they could file until
 * `starlink-intake.requests.submit-anywhere`, which lets them file into a
 * Classification where they are neither: there the request is somebody
 * else's to approve, and goes to that Classification's Supervisor like any
 * Sender's (owner ruling, 2026-10-18).
 *
 * So the trust is asked of the request, not only of the person: a trusted
 * identity, their own request, and a destination inside the scope they hold
 * by assignment (`RequestDestinationService::isAssignedEntityFor()`). One
 * answer for the bot's and the web's routing, the package prompt, and the two
 * commits that run under the request lock — so the route a request takes and
 * the transaction at the end of it cannot disagree.
 */
final readonly class TrustedOwnRequestPolicy
{
    public function __construct(private RequestDestinationService $destinations) {}

    public function settles(RequestInitiatorIdentity $identity, IntakeSubmission $submission): bool
    {
        return $identity->isTrustedInitiator()
            && (int) $submission->created_by_user_id === (int) $identity->user->getKey()
            && $submission->entity_id !== null
            && $this->destinations->isAssignedEntityFor($identity->user, (int) $submission->entity_id);
    }
}
