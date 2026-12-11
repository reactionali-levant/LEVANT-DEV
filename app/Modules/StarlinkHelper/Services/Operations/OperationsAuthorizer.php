<?php

declare(strict_types=1);

namespace App\Modules\StarlinkHelper\Services\Operations;

use App\Models\User;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\AccountScopeResolver;
use App\Modules\Accounts\Services\DeviceIdentityResolution;
use App\Modules\Accounts\Services\DeviceIdentityResolver;
use App\Modules\Accounts\ValueObjects\ProviderDeviceIdentity;
use App\Platform\Auth\Services\PlatformPermissionService;

/**
 * Who may operate which account through the Starlink Extension — and the one
 * place that answer is given.
 *
 * The bearer token's `module.starlink.operations` ability says what a paired
 * DEVICE may attempt; this says what the PERSON holding it may do, on every
 * request rather than once at pairing.
 *
 * ## The Extension rule (owner, 2026-09-26)
 *
 * **Effective `starlink-operations.use` means every Starlink account, through
 * the Extension's operations and nowhere else.** A person restricted to
 * Classification A on the website operates Classification B's accounts in the
 * Extension. That is deliberate: the Extension works on whatever Starlink
 * account is open in front of the employee, and the website scope was never
 * about that.
 *
 * It is narrow on purpose:
 *
 *  - It is decided HERE and only here — `mayOperate()` and
 *    `mayOperateAccount()` — and only the operations module's routes (billing
 *    reserve / commit / release, the operations report, provider sync) ask it.
 *    `AccountScopeResolver` is untouched, so the website, the lookup bot, the
 *    exports and account CRUD keep the person's generic scope exactly as it
 *    was. Latest-code and password-reset have their own rules and never come
 *    here.
 *  - Without the permission there is no operation at all. A generic scope that
 *    happens to include the account does not rescue a missing permission.
 *  - It is authority to OPERATE, not to be TOLD. What the person may learn
 *    about an account — its number, its hierarchy — is still their generic
 *    visibility, `canSee()`, so a conflict with an account outside it is
 *    reported without naming it.
 *
 * `starlink-operations.use` is role-grantable, seeded to `admin` and
 * `employee`; a supervisor or sender is refused even if they somehow hold a
 * token carrying the ability.
 */
final readonly class OperationsAuthorizer
{
    /** The person may not operate at all. */
    public const ERR_FORBIDDEN = 'forbidden';

    /** No device identifier resolved to an account anywhere in the estate. */
    public const ERR_NOT_MATCHED = 'account_not_matched';

    /**
     * Two identifiers off one terminal named different accounts.
     *
     * Resolution is estate-wide now, so the two accounts may include one the
     * caller cannot see; the refusal names neither, and only says their own
     * device evidence disagrees with LEVANT.
     */
    public const ERR_IDENTITY_CONFLICT = 'identity_conflict';

    /** What the Extension may reach for a person: every account, or none. */
    public const REACH_ALL = 'all';

    public const REACH_NONE = 'none';

    public function __construct(
        private PlatformPermissionService $permissions,
        private AccountScopeResolver $scope,
        private DeviceIdentityResolver $devices,
    ) {}

    /** Whether this person may drive Extension operations at all. */
    public function mayOperate(?User $user): bool
    {
        return $user !== null
            && ! $user->isDisabled()
            && $this->permissions->allows($user, PlatformPermissionService::STARLINK_OPERATIONS_USE);
    }

    /**
     * May this person operate this account through the Extension?
     *
     * The Extension rule: yes for every account, whenever they may operate at
     * all. Deliberately not their generic scope — see the class note.
     */
    public function mayOperateAccount(User $user, StarlinkAccount $account): bool
    {
        return $account->exists && $this->mayOperate($user);
    }

    /** The account reach Central Access reports for this person. */
    public function accountReach(?User $user): string
    {
        return $this->mayOperate($user) ? self::REACH_ALL : self::REACH_NONE;
    }

    /**
     * The account a physical terminal belongs to, across the whole estate.
     *
     * Identity is the DEVICE, not the provider's `accountReferenceId`: a
     * transferred device keeps its dish and gets a new ACC. Dish serial, then
     * KIT, then UT, disagreement refused rather than ranked.
     *
     * Every account takes part, because an operator may operate every account
     * — and a conflict with a row the caller cannot see must still refuse,
     * never be skipped. Nothing about that row is returned to the caller by
     * the routes that ask.
     */
    public function resolveDevice(User $user, ProviderDeviceIdentity $identity): DeviceIdentityResolution
    {
        if (! $identity->hasEvidence() || ! $this->mayOperate($user)) {
            return DeviceIdentityResolution::notFound();
        }

        return $this->devices->resolve(StarlinkAccount::query(), $identity);
    }

    /**
     * May this person be TOLD about this account — its number, its place in
     * the hierarchy?
     *
     * Their generic visibility through `AccountScopeResolver`, the same answer
     * the website gives. Operation authority never widens it.
     */
    public function canSee(User $user, int $accountId): bool
    {
        return $this->scope
            ->apply(StarlinkAccount::query()->whereKey($accountId), $user)
            ->exists();
    }
}
