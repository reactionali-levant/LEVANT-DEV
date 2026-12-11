<?php

declare(strict_types=1);

namespace App\Platform\Auth\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Auth\Models\PlatformRole;
use App\Platform\Auth\Support\AccessChangeRefused;
use Illuminate\Support\Facades\DB;

/**
 * Creating roles and deciding what each one may do.
 *
 * ## Who may
 *
 * `platform.permissions.manage`, held BY NAME. It is EXPLICIT_ONLY, so no role
 * — custom or system, `admin` included — can hand itself the power to redefine
 * roles. Editing a role changes what every one of its members may do, which is
 * a wider act than granting one person one key, and that key already governs
 * the narrower act.
 *
 * ## What a role can never carry
 *
 *  - an EXPLICIT_ONLY key (shown as «فردي فقط»): refused, not dropped;
 *  - for `billing`, anything outside `BILLING_ALLOWED` — the allow-list is
 *    enforced at evaluation too, so this refusal only stops an editor showing
 *    a tick that would mean nothing;
 *  - the scope default key: a role says "all accounts" through
 *    `account_scope_default`, which is its own field.
 *
 * ## Concurrency
 *
 * Every write names the `lock_version` it read, re-reads the row under
 * `lockForUpdate()` and refuses a stale version with 409. The permission set
 * is replaced inside the same transaction, so a role is never observed with
 * half of an edit applied. Ordinary admin CRUD needs nothing more.
 */
final class PlatformRoleService
{
    public const SCOPE_ALL = 'all';

    public const SCOPE_RESTRICTED = 'restricted';

    private const KEY_PATTERN = '/^[a-z][a-z0-9_]{2,31}$/';

    public function __construct(
        private readonly PlatformPermissionService $permissions,
        private readonly PlatformRoleRegistry $roles,
        private readonly AuditLogger $audit,
    ) {}

    public function create(User $actor, string $key, string $name, ?string $description, string $scopeDefault): PlatformRole
    {
        $key = trim($key);
        $name = $this->validName($name);
        $description = $this->validDescription($description);
        $this->assertScopeValue($scopeDefault);
        if (preg_match(self::KEY_PATTERN, $key) !== 1) {
            throw new AccessChangeRefused('invalid_role_key');
        }

        return $this->write($actor, 'create', $key, function (User $lockedActor) use ($key, $name, $description, $scopeDefault): PlatformRole {
            if (PlatformRole::query()->whereRaw('LOWER(`key`) = ?', [strtolower($key)])->exists()) {
                throw new AccessChangeRefused('role_key_taken', 409);
            }
            $this->assertNameFree($name, null);

            $role = new PlatformRole;
            $role->forceFill([
                'key' => $key,
                'name' => $name,
                'description' => $description,
                'is_system' => false,
                'is_active' => true,
                'lock_version' => 1,
                'created_by_user_id' => $lockedActor->id,
                'updated_by_user_id' => $lockedActor->id,
            ])->save();

            if ($scopeDefault === self::SCOPE_ALL) {
                $this->setScopeDefaultRow($key, true);
            }

            $this->audit->success('platform', 'platform.role.created', $lockedActor, [
                'role' => $key,
                'name' => $name,
                'account_scope_default' => $scopeDefault,
            ]);

            return $role;
        });
    }

    /**
     * Name, description, active flag and default scope. Any subset.
     *
     * @param  array{name?:string,description?:string|null,is_active?:bool,account_scope_default?:string}  $changes
     */
    public function update(User $actor, string $key, int $version, array $changes): PlatformRole
    {
        return $this->write($actor, 'update', $key, function (User $lockedActor) use ($key, $version, $changes): PlatformRole {
            $role = $this->lockedRole($key, $version);
            $diff = [];

            if (array_key_exists('name', $changes)) {
                $name = $this->validName((string) $changes['name']);
                if ($name !== $role->name) {
                    $this->assertNameFree($name, $role->id);
                    $diff['name'] = [$role->name, $name];
                    $role->name = $name;
                }
            }
            if (array_key_exists('description', $changes)) {
                $description = $this->validDescription($changes['description']);
                if ($description !== $role->description) {
                    $diff['description'] = [$role->description !== null, $description !== null];
                    $role->description = $description;
                }
            }
            if (array_key_exists('is_active', $changes) && (bool) $changes['is_active'] !== $role->is_active) {
                if ($role->is_system) {
                    // The platform's own code names these roles; switching one
                    // off would strand the workflows that depend on it.
                    throw new AccessChangeRefused('system_role_protected', 409);
                }
                $diff['is_active'] = [$role->is_active, (bool) $changes['is_active']];
                $role->is_active = (bool) $changes['is_active'];
            }
            if (array_key_exists('account_scope_default', $changes)) {
                $scope = (string) $changes['account_scope_default'];
                $this->assertScopeValue($scope);
                $current = $this->scopeDefault($key);
                if ($scope !== $current) {
                    if ($scope === self::SCOPE_ALL && $this->roles->isAssignmentRole($key)) {
                        // A sender or supervisor sees its assignment. A role
                        // default of "everything" would read as a promise the
                        // resolver deliberately never keeps.
                        throw new AccessChangeRefused('assignment_role_scope');
                    }
                    $this->setScopeDefaultRow($key, $scope === self::SCOPE_ALL);
                    $diff['account_scope_default'] = [$current, $scope];
                }
            }

            if ($diff === []) {
                return $role;
            }

            $role->forceFill([
                'lock_version' => $role->lock_version + 1,
                'updated_by_user_id' => $lockedActor->id,
            ])->save();

            $action = isset($diff['is_active']) && count($diff) === 1
                ? ($role->is_active ? 'platform.role.activated' : 'platform.role.deactivated')
                : 'platform.role.updated';
            $this->audit->success('platform', $action, $lockedActor, [
                'role' => $key,
                'changes' => $diff,
            ]);

            return $role;
        });
    }

    /**
     * Replace the role's permission set with exactly `$keys`.
     *
     * The whole set, never a delta: the editor submits what it shows, and the
     * version check makes "what it shows" the state it was read from.
     *
     * @param  list<string>  $keys
     */
    public function syncPermissions(User $actor, string $key, int $version, array $keys): PlatformRole
    {
        $desired = array_values(array_unique(array_map('strval', $keys)));

        return $this->write($actor, 'permissions', $key, function (User $lockedActor) use ($key, $version, $desired): PlatformRole {
            $role = $this->lockedRole($key, $version);

            foreach ($desired as $permission) {
                if ($permission === PlatformPermissionService::SCOPE_DEFAULT_KEY) {
                    throw new AccessChangeRefused('scope_is_not_a_permission', 422, ['permission' => $permission]);
                }
                if (! $this->permissions->isKnown($permission)) {
                    throw new AccessChangeRefused('unknown_permission', 422, ['permission' => $permission]);
                }
                if ($this->permissions->isExplicitOnly($permission)) {
                    throw new AccessChangeRefused('explicit_only_not_role_assignable', 422, ['permission' => $permission]);
                }
                if ($key === User::ROLE_BILLING && ! $this->permissions->isBillingAllowed($permission)) {
                    throw new AccessChangeRefused('billing_role_restricted', 422, ['permission' => $permission]);
                }
            }

            $current = array_values(array_filter(
                $this->permissions->roleKeys($key),
                fn (string $permission): bool => $permission !== PlatformPermissionService::SCOPE_DEFAULT_KEY,
            ));
            $added = array_values(array_diff($desired, $current));
            $removed = array_values(array_diff($current, $desired));

            if ($added === [] && $removed === []) {
                return $role;
            }

            if ($removed !== []) {
                $removedIds = DB::table('platform_permissions')->whereIn('key', $removed)->pluck('id');
                DB::table('platform_role_permissions')
                    ->where('role', $key)
                    ->whereIn('permission_id', $removedIds)
                    ->delete();
            }
            if ($added !== []) {
                $now = now();
                DB::table('platform_permissions')->insertOrIgnore(array_map(
                    fn (string $permission): array => ['key' => $permission, 'created_at' => $now, 'updated_at' => $now],
                    $added,
                ));
                $ids = DB::table('platform_permissions')->whereIn('key', $added)->pluck('id');
                DB::table('platform_role_permissions')->insertOrIgnore($ids->map(fn ($id): array => [
                    'role' => $key,
                    'permission_id' => $id,
                    'created_at' => $now,
                    'updated_at' => $now,
                ])->all());
            }

            $role->forceFill([
                'lock_version' => $role->lock_version + 1,
                'updated_by_user_id' => $lockedActor->id,
            ])->save();

            $this->audit->success('platform', 'platform.role.permissions_changed', $lockedActor, [
                'role' => $key,
                'added' => $added,
                'removed' => $removed,
            ]);

            return $role;
        });
    }

    /**
     * Delete a custom role nobody holds.
     *
     * Refused while any user — active or disabled — carries it, or a pending
     * invitation would hand it out: deleting it underneath them would leave a
     * `users.role` that names nothing. Reassign first; the refusal says how
     * many are in the way.
     */
    public function delete(User $actor, string $key, int $version): void
    {
        $this->write($actor, 'delete', $key, function (User $lockedActor) use ($key, $version): void {
            $role = $this->lockedRole($key, $version);
            if ($role->is_system) {
                throw new AccessChangeRefused('system_role_protected', 409);
            }

            $users = User::query()->where('role', $key)->count();
            $invites = DB::table('user_invites')
                ->where('role', $key)
                ->whereNull('accepted_at')
                ->where('expires_at', '>', now())
                ->count();
            if ($users > 0 || $invites > 0) {
                throw new AccessChangeRefused('role_in_use', 409, ['users' => $users, 'pending_invites' => $invites]);
            }

            DB::table('platform_role_permissions')->where('role', $key)->delete();
            $role->delete();

            $this->audit->success('platform', 'platform.role.deleted', $lockedActor, [
                'role' => $key,
                'name' => $role->name,
            ]);
        });
    }

    /** `all` when the role carries the scope-default row, `restricted` otherwise. */
    public function scopeDefault(string $key): string
    {
        return in_array(PlatformPermissionService::SCOPE_DEFAULT_KEY, $this->permissions->roleKeys($key), true)
            ? self::SCOPE_ALL
            : self::SCOPE_RESTRICTED;
    }

    /**
     * @template T
     *
     * @param  callable(User):T  $work
     * @return T
     */
    private function write(User $actor, string $operation, string $key, callable $work): mixed
    {
        try {
            return DB::transaction(function () use ($actor, $work): mixed {
                $lockedActor = User::query()->lockForUpdate()->find($actor->id);
                if ($lockedActor === null
                    || $lockedActor->isDisabled()
                    || ! $this->permissions->hasExplicitPermission($lockedActor, PlatformPermissionService::PERMISSIONS_MANAGE)) {
                    throw AccessChangeRefused::forbidden();
                }

                return $work($lockedActor);
            }, 3);
        } catch (AccessChangeRefused $e) {
            if ($e->status === 403) {
                $this->audit->denied('platform', 'platform.role.change_denied', User::query()->find($actor->id), [
                    'role' => mb_substr($key, 0, 32),
                    'operation' => $operation,
                ]);
            }
            throw $e;
        }
    }

    private function lockedRole(string $key, int $version): PlatformRole
    {
        $role = PlatformRole::query()->where('key', $key)->lockForUpdate()->first();
        if ($role === null) {
            throw new AccessChangeRefused('role_not_found', 404);
        }
        if ($role->lock_version !== $version) {
            throw AccessChangeRefused::versionConflict($role->lock_version);
        }

        return $role;
    }

    private function setScopeDefaultRow(string $key, bool $all): void
    {
        $now = now();
        DB::table('platform_permissions')->insertOrIgnore([
            'key' => PlatformPermissionService::SCOPE_DEFAULT_KEY,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $permissionId = DB::table('platform_permissions')
            ->where('key', PlatformPermissionService::SCOPE_DEFAULT_KEY)
            ->value('id');

        if ($all) {
            DB::table('platform_role_permissions')->insertOrIgnore([
                'role' => $key,
                'permission_id' => $permissionId,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            return;
        }

        DB::table('platform_role_permissions')
            ->where('role', $key)
            ->where('permission_id', $permissionId)
            ->delete();
    }

    private function validName(string $name): string
    {
        $name = trim(preg_replace('/\s+/u', ' ', $name) ?? '');
        if ($name === '' || mb_strlen($name) > 120) {
            throw new AccessChangeRefused('invalid_role_name');
        }

        return $name;
    }

    private function validDescription(mixed $description): ?string
    {
        if ($description === null) {
            return null;
        }
        $description = trim((string) $description);
        if (mb_strlen($description) > 500) {
            throw new AccessChangeRefused('invalid_role_description');
        }

        return $description === '' ? null : $description;
    }

    private function assertNameFree(string $name, ?int $exceptId): void
    {
        $taken = PlatformRole::query()
            ->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])
            ->when($exceptId !== null, fn ($query) => $query->whereKeyNot($exceptId))
            ->exists();
        if ($taken) {
            throw new AccessChangeRefused('duplicate_role_name', 409);
        }
    }

    private function assertScopeValue(string $scope): void
    {
        if (! in_array($scope, [self::SCOPE_ALL, self::SCOPE_RESTRICTED], true)) {
            throw new AccessChangeRefused('invalid_scope_mode');
        }
    }
}
