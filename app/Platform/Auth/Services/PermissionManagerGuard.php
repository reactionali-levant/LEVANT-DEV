<?php

declare(strict_types=1);

namespace App\Platform\Auth\Services;

use App\Models\User;
use App\Platform\Auth\Support\AccessChangeRefused;
use Illuminate\Support\Facades\DB;

/**
 * The access-control system must not be able to remove its own last manager.
 *
 * `platform.permissions.manage` is EXPLICIT_ONLY — held by a named person,
 * never by a role — and a holder cannot revoke it from themselves (every grant
 * path refuses `cannot_self`). So the one ordinary way to leave the platform
 * with nobody able to manage roles and permissions is to DISABLE the last
 * active holder; deletion requires disabling first. This refuses that.
 *
 * There is no hidden superuser behind it. If the last holder is lost some
 * other way, the recovery path is the documented one:
 * `php artisan platform:grant-explicit-permission <email> platform.permissions.manage`
 * on the server.
 *
 * Must run inside the caller's transaction: it locks every active holder, in
 * id order, so two administrators disabling the last two managers at the same
 * moment cannot each see the other as the one who remains.
 */
final class PermissionManagerGuard
{
    public function __construct(private readonly PlatformPermissionService $permissions) {}

    public function assertNotLastManager(User $target): void
    {
        $holderIds = DB::table('platform_user_permissions as up')
            ->join('platform_permissions as p', 'p.id', '=', 'up.permission_id')
            ->where('p.key', PlatformPermissionService::PERMISSIONS_MANAGE)
            ->where('up.effect', PlatformPermissionService::EFFECT_ALLOW)
            ->pluck('up.user_id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        $locked = User::query()
            ->whereIn('id', array_values(array_unique([...$holderIds, $target->id])))
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        $lockedTarget = $locked->get($target->id);
        if ($lockedTarget === null
            || $lockedTarget->isDisabled()
            || ! $this->permissions->hasExplicitPermission($lockedTarget, PlatformPermissionService::PERMISSIONS_MANAGE)) {
            return;
        }

        $others = $locked->filter(fn (User $user): bool => $user->id !== $target->id
            && ! $user->isDisabled()
            && $this->permissions->hasExplicitPermission($user, PlatformPermissionService::PERMISSIONS_MANAGE));

        if ($others->isEmpty()) {
            throw new AccessChangeRefused('last_permission_manager', 409);
        }
    }
}
