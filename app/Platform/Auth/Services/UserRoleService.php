<?php

declare(strict_types=1);

namespace App\Platform\Auth\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class UserRoleService
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly PlatformRoleRegistry $roles,
        private readonly IntakeIdentityLinkGuard $intakeIdentities,
    ) {}

    /**
     * @throws InvalidArgumentException forbidden | cannot_self | invalid_role
     *                                  | role_inactive | IntakeIdentityLinkGuard::ERR_LINKED
     */
    public function changeByAdmin(User $actor, User $target, string $role): User
    {
        if ($actor->isDisabled() || ! $actor->isAdmin()) {
            $this->audit->denied('platform', 'user.role.change_denied', $actor, ['target_user_id' => $target->id]);
            throw new InvalidArgumentException('forbidden');
        }
        if ($actor->id === $target->id) {
            throw new InvalidArgumentException('cannot_self');
        }
        $this->assertValid($role);

        $oldRole = $target->role;
        $refusedFor = null;
        $changed = DB::transaction(function () use ($target, $role, &$refusedFor): ?User {
            $locked = User::whereKey($target->id)->lockForUpdate()->firstOrFail();
            // Decided on the locked row: the dedicated Sender and Supervisor
            // flows lock the same user before they change its identity.
            $refusedFor = $this->intakeIdentities->roleChangeConflict($locked, $role);
            if ($refusedFor !== null) {
                return null;
            }

            $locked->forceFill([
                'role' => $role,
                'is_admin' => $role === User::ROLE_ADMIN,
            ])->save();

            return $locked;
        });

        if ($changed === null) {
            $this->audit->denied('platform', 'user.role.change_denied', $actor, [
                'target_user_id' => $target->id,
                'new_role' => $role,
                'reason' => IntakeIdentityLinkGuard::ERR_LINKED,
                'identity' => $refusedFor,
            ]);

            throw new InvalidArgumentException(IntakeIdentityLinkGuard::ERR_LINKED);
        }
        $target = $changed;

        $this->audit->success('platform', 'user.role.changed', $actor, [
            'target_user_id' => $target->id,
            'target_email' => $target->email,
            'old_role' => $oldRole,
            'new_role' => $target->role,
        ]);

        return $target->refresh();
    }

    /**
     * The role an accepted invitation carries. Guarded like an administrator's
     * change: an invitation for somebody who already holds an active Intake
     * identity may not re-role them out of it.
     *
     * It takes no lock of its own: every caller passes a user created in the
     * same transaction or one it already holds under `lockForUpdate()`
     * (invitation acceptance, bot provisioning). A new caller must do the same.
     *
     * @throws InvalidArgumentException invalid_role | role_inactive | IntakeIdentityLinkGuard::ERR_LINKED
     */
    public function applyInvitedRole(User $user, string $role): User
    {
        $this->assertValid($role);
        if ($user->exists && $this->intakeIdentities->roleChangeConflict($user, $role) !== null) {
            throw new InvalidArgumentException(IntakeIdentityLinkGuard::ERR_LINKED);
        }
        $user->forceFill([
            'role' => $role,
            'is_admin' => $role === User::ROLE_ADMIN,
        ])->save();

        return $user->refresh();
    }

    /**
     * A role may be GIVEN only while it exists and is active.
     *
     * The legal keys are `platform_roles`, not a constant, so an administrator
     * can create one without a deployment. A deactivated role keeps its
     * existing members — deactivating never silently strips anybody's access —
     * but is refused as a new assignment, which is the whole of what
     * deactivation means.
     */
    private function assertValid(string $role): void
    {
        if (! $this->roles->exists($role)) {
            throw new InvalidArgumentException('invalid_role');
        }
        if (! $this->roles->isAssignable($role)) {
            throw new InvalidArgumentException('role_inactive');
        }
    }
}
