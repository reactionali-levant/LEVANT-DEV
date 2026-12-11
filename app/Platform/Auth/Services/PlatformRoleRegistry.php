<?php

declare(strict_types=1);

namespace App\Platform\Auth\Services;

use App\Models\User;
use App\Platform\Auth\Models\PlatformRole;
use Illuminate\Support\Facades\Schema;

/**
 * Which roles exist, read from `platform_roles`.
 *
 * Replaces `User::ROLES` as the answer to "is this a role somebody may be
 * given". The constant survives because code that means ONE specific role —
 * `billing`'s allow-list, the intake identities, the admin shell — must keep
 * naming it; what changed is that the set of legal keys is data.
 *
 * Before the table exists (a fresh database mid-migration) the six shipped
 * keys are the answer, so an early caller behaves exactly as it did.
 */
final class PlatformRoleRegistry
{
    /** Roles whose scope is their intake assignment, never a mode or a generic grant. */
    public const ASSIGNMENT_ROLES = [User::ROLE_CLASSIFICATION_SUPERVISOR, User::ROLE_SENDER];

    public function find(string $key): ?PlatformRole
    {
        if (! Schema::hasTable('platform_roles')) {
            return null;
        }

        return PlatformRole::query()->where('key', $key)->first();
    }

    public function exists(string $key): bool
    {
        if (! Schema::hasTable('platform_roles')) {
            return in_array($key, User::ROLES, true);
        }

        return PlatformRole::query()->where('key', $key)->exists();
    }

    /** May somebody be given this role now? Existing and active. */
    public function isAssignable(string $key): bool
    {
        if (! Schema::hasTable('platform_roles')) {
            return in_array($key, User::ROLES, true);
        }

        return PlatformRole::query()->where('key', $key)->where('is_active', true)->exists();
    }

    /** A role an administrator created, as opposed to one the platform ships. */
    public function isCustom(string $key): bool
    {
        $role = $this->find($key);

        return $role !== null && ! $role->is_system;
    }

    public function isAssignmentRole(string $key): bool
    {
        return in_array($key, self::ASSIGNMENT_ROLES, true);
    }

    /** @return list<PlatformRole> */
    public function all(): array
    {
        if (! Schema::hasTable('platform_roles')) {
            return [];
        }

        return PlatformRole::query()
            ->orderByDesc('is_system')
            ->orderBy('id')
            ->get()
            ->all();
    }
}
