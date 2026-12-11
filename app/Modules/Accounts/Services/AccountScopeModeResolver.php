<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services;

use App\Models\User;
use App\Platform\Auth\Services\PlatformPermissionService;

/**
 * Is this person's account visibility unrestricted, restricted to grants, or
 * bound to an intake assignment — and who decided it.
 *
 * ## One explicit answer
 *
 * The mode used to be implicit: whoever held `starlink-accounts.view.all` saw
 * everything, everybody else saw their grants, and nothing on screen said
 * which rule applied to whom. It is now resolved here, in this order:
 *
 *   1. a sender or classification supervisor → `assignment`: their intake
 *      assignment — a sender's Entities (one or several), a supervisor's one
 *      Classification — whatever else is set. An intake identity is never
 *      widened by a platform setting, and `ScopeGrantService` refuses to set
 *      one;
 *   2. the person's own `users.account_scope_mode` (`all` / `restricted`);
 *   3. otherwise the role's default — `all` when the role carries the
 *      scope-default row, `restricted` when it does not.
 *
 * `restricted` with no grants is ZERO accounts. There is no reading of an empty
 * grant list that means "everything".
 *
 * Every caller that used to ask `allows($user, view.all)` asks
 * `isUnrestricted()` instead, so a person set to `restricted` inside an
 * `all` role is restricted everywhere at once.
 */
final class AccountScopeModeResolver
{
    public const MODE_ALL = 'all';

    public const MODE_RESTRICTED = 'restricted';

    public const MODE_ASSIGNMENT = 'assignment';

    public const SOURCE_ASSIGNMENT = 'assignment';

    public const SOURCE_USER = 'user';

    public const SOURCE_ROLE = 'role';

    public function __construct(
        private readonly PlatformPermissionService $permissions,
        private readonly UserAssignmentService $assignments,
    ) {}

    public function effectiveMode(User $user): string
    {
        return $this->resolve($user)[0];
    }

    /** Where the effective mode came from: `assignment`, `user` or `role`. */
    public function source(User $user): string
    {
        return $this->resolve($user)[1];
    }

    /**
     * Every account, with no grant to issue or forget.
     *
     * Also requires `starlink-accounts.view`: "unrestricted" describes WHICH
     * accounts, and somebody who may not see accounts at all sees none of them
     * however their scope is set. That keeps `billing` — refused the account
     * domain outright — from ever counting as a global actor.
     */
    public function isUnrestricted(User $user): bool
    {
        return ! $user->isDisabled()
            && $this->effectiveMode($user) === self::MODE_ALL
            && $this->permissions->allows($user, PlatformPermissionService::ACCOUNTS_VIEW);
    }

    public function roleDefault(string $role): string
    {
        return in_array(PlatformPermissionService::SCOPE_DEFAULT_KEY, $this->permissions->roleKeys($role), true)
            ? self::MODE_ALL
            : self::MODE_RESTRICTED;
    }

    /** @return array{0:string,1:string} */
    private function resolve(User $user): array
    {
        if ($this->assignments->requiresAssignment($user)) {
            return [self::MODE_ASSIGNMENT, self::SOURCE_ASSIGNMENT];
        }

        $own = $user->account_scope_mode;
        if ($own === self::MODE_ALL || $own === self::MODE_RESTRICTED) {
            return [$own, self::SOURCE_USER];
        }

        return [$this->roleDefault((string) $user->role), self::SOURCE_ROLE];
    }
}
