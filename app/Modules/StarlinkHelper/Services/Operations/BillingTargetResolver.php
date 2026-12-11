<?php

declare(strict_types=1);

namespace App\Modules\StarlinkHelper\Services\Operations;

use App\Models\User;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\DeviceIdentityResolver;
use App\Modules\Accounts\Services\ProviderSync\CompanyAliasResolution;
use App\Modules\Accounts\Services\ProviderSync\CompanyAliasResolver;
use App\Modules\Accounts\ValueObjects\ProviderDeviceIdentity;

/**
 * Which LEVANT account a billing reservation is for.
 *
 * ## The company login first
 *
 * The signed-in Starlink login names the account: `ahmadsyria<N>` is `N`,
 * `ahmadsham<N>` is `M<N>` — `CompanyAliasResolver`, the same parser direct
 * sync uses. A serial is NOT required: an account whose dish Starlink has not
 * reported yet is exactly the one that most needs a billing mailbox, and the
 * device-only lookup could never find it.
 *
 * The device, when the extension read one, is VALIDATION. It is checked
 * against the whole estate, not the caller's scope: if the dish is registered
 * on another account, the login and LEVANT disagree about which account this
 * is, and a billing mailbox written on that basis lands on a disputed account.
 * The refusal names nothing — not the other account, not its number — so it
 * confirms only what direct sync already reports: this device is registered
 * elsewhere.
 *
 * ## The older client
 *
 * A request carrying no `alias_evidence` is the extension version that
 * predates this, and is resolved by the device — across the estate, like
 * every operations lookup. A request that CARRIES alias evidence is never
 * quietly downgraded to that path: no company login is `alias_missing`, two
 * numbers is `alias_ambiguous`.
 *
 * ## Which accounts
 *
 * Every account, for a holder of `starlink-operations.use` — the Extension
 * rule `OperationsAuthorizer` owns. The person's website scope does not
 * narrow it.
 */
final readonly class BillingTargetResolver
{
    public const ERR_ALIAS_MISSING = 'alias_missing';

    public const ERR_ALIAS_AMBIGUOUS = 'alias_ambiguous';

    public const ERR_DEVICE_REGISTERED_ELSEWHERE = 'device_registered_elsewhere';

    public function __construct(
        private OperationsAuthorizer $authorizer,
        private CompanyAliasResolver $aliases,
        private DeviceIdentityResolver $devices,
    ) {}

    /**
     * @param  list<string>|null  $aliasEmails  null when the client sent no alias evidence at all
     * @return StarlinkAccount|string the account, or a refusal code
     */
    public function resolve(User $user, ?array $aliasEmails, ProviderDeviceIdentity $device): StarlinkAccount|string
    {
        if ($aliasEmails === null) {
            return $this->byDevice($user, $device);
        }

        $alias = $this->aliases->resolve($aliasEmails);
        if ($alias->status === CompanyAliasResolution::AMBIGUOUS) {
            return self::ERR_ALIAS_AMBIGUOUS;
        }
        if (! $alias->isResolved()) {
            return self::ERR_ALIAS_MISSING;
        }

        // The exact string: `271` is never `M271`, and never `0271`.
        $account = StarlinkAccount::query()->where('account_number', $alias->accountNumber())->first();

        // The Extension rule: an operator may operate every account, so the
        // only question left is whether the account exists.
        if ($account === null || ! $this->authorizer->mayOperateAccount($user, $account)) {
            return OperationsAuthorizer::ERR_NOT_MATCHED;
        }

        if ($device->hasEvidence()) {
            $resolution = $this->devices->resolve(StarlinkAccount::query(), $device);
            $elsewhere = $resolution->reason === DeviceIdentityResolver::CONFLICT
                || ($resolution->account !== null && ! $resolution->account->is($account));
            if ($elsewhere) {
                return self::ERR_DEVICE_REGISTERED_ELSEWHERE;
            }
        }

        return $account;
    }

    private function byDevice(User $user, ProviderDeviceIdentity $device): StarlinkAccount|string
    {
        $resolution = $this->authorizer->resolveDevice($user, $device);
        if ($resolution->reason === DeviceIdentityResolver::CONFLICT) {
            return OperationsAuthorizer::ERR_IDENTITY_CONFLICT;
        }

        return $resolution->isMatched() ? $resolution->account : OperationsAuthorizer::ERR_NOT_MATCHED;
    }
}
