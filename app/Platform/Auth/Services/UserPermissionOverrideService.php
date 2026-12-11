<?php

declare(strict_types=1);

namespace App\Platform\Auth\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Auth\Models\PlatformPermission;
use App\Platform\Auth\Models\PlatformUserPermission;
use App\Platform\Auth\Support\AccessChangeRefused;
use Illuminate\Support\Facades\DB;

/**
 * Setting one person's own answer for one permission: inherit, allow or deny.
 *
 * The precedence those rows produce is decided in exactly one place,
 * `PlatformPermissionService::decide()`. This class only writes the row, and
 * refuses the statements that would mean something different from what the
 * editor showed:
 *
 *  - deny on an EXPLICIT_ONLY key — there is no role grant to withhold, so the
 *    only honest states are "held by name" and "not held";
 *  - allow on a key `billing` may never hold, for a `billing` user — the
 *    evaluator would veto it anyway, and a row that looks like a grant and
 *    means nothing is the defect `BILLING_ALLOWED` exists to prevent;
 *  - anything on the scope-default key, which is a person's scope mode, not a
 *    permission.
 *
 * Authority is `platform.permissions.manage` held BY NAME, never your own
 * record, under row locks on both people and the audit written in the same
 * transaction.
 */
final class UserPermissionOverrideService
{
    public const STATE_INHERIT = 'inherit';

    public const STATES = [
        self::STATE_INHERIT,
        PlatformPermissionService::EFFECT_ALLOW,
        PlatformPermissionService::EFFECT_DENY,
    ];

    public function __construct(
        private readonly PlatformPermissionService $permissions,
        private readonly AuditLogger $audit,
    ) {}

    public function set(User $actor, User $target, string $permission, string $state): string
    {
        if (! in_array($state, self::STATES, true)) {
            throw new AccessChangeRefused('invalid_override_state');
        }
        if (! $this->permissions->isOverridable($permission)) {
            throw new AccessChangeRefused(
                $permission === PlatformPermissionService::SCOPE_DEFAULT_KEY ? 'scope_is_not_a_permission' : 'unknown_permission',
            );
        }
        if ($state === PlatformPermissionService::EFFECT_DENY && $this->permissions->isExplicitOnly($permission)) {
            throw new AccessChangeRefused('explicit_only_has_no_deny');
        }

        try {
            return DB::transaction(function () use ($actor, $target, $permission, $state): string {
                $lockedActor = User::query()->lockForUpdate()->find($actor->id);
                $lockedTarget = User::query()->lockForUpdate()->find($target->id);
                $allowed = $lockedActor !== null
                    && $lockedTarget !== null
                    && ! $lockedActor->isDisabled()
                    && $this->permissions->hasExplicitPermission($lockedActor, PlatformPermissionService::PERMISSIONS_MANAGE);
                if (! $allowed) {
                    throw AccessChangeRefused::forbidden();
                }
                if ($lockedActor->id === $lockedTarget->id) {
                    throw new AccessChangeRefused('cannot_self');
                }
                if ($lockedTarget->isDisabled()) {
                    throw new AccessChangeRefused('user_disabled', 409);
                }
                if ($state === PlatformPermissionService::EFFECT_ALLOW
                    && $lockedTarget->role === User::ROLE_BILLING
                    && ! $this->permissions->isBillingAllowed($permission)) {
                    throw new AccessChangeRefused('billing_role_restricted');
                }

                $permissionModel = PlatformPermission::query()->where('key', $permission)->lockForUpdate()->first();
                if ($permissionModel === null) {
                    $permissionModel = new PlatformPermission;
                    $permissionModel->forceFill(['key' => $permission])->save();
                }

                $row = PlatformUserPermission::query()
                    ->where('user_id', $lockedTarget->id)
                    ->where('permission_id', $permissionModel->id)
                    ->lockForUpdate()
                    ->first();
                $from = $row === null ? self::STATE_INHERIT : (string) $row->effect;
                if ($from === $state) {
                    return $state;
                }

                if ($state === self::STATE_INHERIT) {
                    $row?->delete();
                } else {
                    $row ??= new PlatformUserPermission;
                    $row->forceFill([
                        'user_id' => $lockedTarget->id,
                        'permission_id' => $permissionModel->id,
                        'effect' => $state,
                        'granted_by_user_id' => $lockedActor->id,
                        'granted_at' => now(),
                    ])->save();
                }

                $this->audit->success('platform', 'platform.permission.override_changed', $lockedActor, [
                    'target_user_id' => $lockedTarget->id,
                    'permission' => $permission,
                    'from' => $from,
                    'to' => $state,
                ]);

                return $state;
            }, 3);
        } catch (AccessChangeRefused $e) {
            if ($e->status === 403) {
                $this->audit->denied('platform', 'platform.permission.override_denied', User::query()->find($actor->id), [
                    'target_user_id' => $target->id,
                    'permission' => $permission,
                ]);
            }
            throw $e;
        }
    }
}
