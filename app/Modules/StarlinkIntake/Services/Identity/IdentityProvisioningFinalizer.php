<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\Identity;

use App\Models\User;
use App\Modules\StarlinkIntake\Models\IntakeIdentityProvisioning;
use App\Platform\Auth\Models\UserInvite;

/**
 * The one entry point the invitation pipeline calls.
 *
 * Keeps `InviteController` from knowing which identity services exist or which
 * roles have hierarchy to settle: it hands over the accepted invitation and the
 * user, and this dispatches by the role recorded on the pending provisioning
 * row. An invitation with no provisioning row — every ordinary admin, employee
 * or billing invite — falls through untouched, so the existing flow is
 * unchanged for everybody it does not concern.
 *
 * Both branches are idempotent and transactional in their own service, so a
 * replayed acceptance is a no-op rather than a second assignment.
 */
final readonly class IdentityProvisioningFinalizer
{
    public function __construct(
        private SenderIdentityService $senders,
        private SupervisorIdentityService $supervisors,
    ) {}

    public function finalize(UserInvite $invite, User $user): void
    {
        $provisioning = IntakeIdentityProvisioning::query()
            ->where('user_invite_id', $invite->id)
            ->first();

        if ($provisioning === null || $provisioning->isCompleted()) {
            return;
        }

        match ($provisioning->role) {
            User::ROLE_SENDER => $this->senders->finalizeInvitation($provisioning, $user),
            User::ROLE_CLASSIFICATION_SUPERVISOR => $this->supervisors->finalizeInvitation($provisioning, $user),
            default => null,
        };
    }
}
