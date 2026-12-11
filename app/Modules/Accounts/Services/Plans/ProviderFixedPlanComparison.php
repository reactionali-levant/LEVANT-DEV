<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\Plans;

use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\ProviderSync\CompanyAliasResolver;
use App\Modules\Accounts\Services\ProviderSync\ProviderFixedPlanResolver;
use App\Modules\Accounts\Services\ProviderSync\ProviderSnapshot;
use App\Modules\Accounts\ValueObjects\DeviceIdentityComparison;

/** Read projection only. A read signature never grants a provider write. */
final readonly class ProviderFixedPlanComparison
{
    public function __construct(private ProviderFixedPlanResolver $resolver, private CompanyAliasResolver $aliases) {}

    public static function mode(): string
    {
        $mode = config('accounts.provider_fixed_plan_sync_mode', 'off');

        return in_array($mode, ['shadow', 'live'], true) ? $mode : 'off';
    }

    public static function applicable(StarlinkAccount $account): bool
    {
        return $account->commercial_plan_id !== null || self::mode() !== 'off';
    }

    /**
     * Whether a provider sync must leave `financial_value_amount` alone — the
     * ONE rule the writer (ProviderSyncService, on the locked row) and the
     * panel (ProviderConvergence, on the row it was handed) decide on, so the
     * panel does not call a field "synced" that the sync no longer writes, nor
     * hide one it still does.
     *
     * Armed, the reviewed plan/price binding replaces the legacy derivation
     * for every line. Off, an account carrying a commercial price version or
     * quote keeps its amount too: the month export bills it from that price
     * (and refuses it, never falls back, when the price is unusable), and the
     * legacy A/B regeneration does the same for a USD fixed-plan price — so a
     * 65/130 the sync derived priced nothing on it. It only moved the money
     * off the plan the invoice bills — M2903 read 130 beside Roam 100 GB — and
     * re-hashed the invoice's master data for a change nobody made. The A/B
     * path still reads the amount behind a data-block base price, which this
     * cannot move (a Priority product derives no 65/130), and behind a
     * non-USD price version, which it would freeze — LEVANT prices in USD
     * (owner, 2026-10-28), and the month export refuses a non-USD price
     * outright. An account with no price link is still billed from the
     * amount, so the sync keeps it current.
     *
     * Keyed off the price link, not `applicable()`'s plan id: a plan id alone
     * is not what the invoice bills from.
     */
    public static function isLegacyAmountPreserved(StarlinkAccount $account): bool
    {
        return self::mode() !== 'off'
            || $account->commercial_plan_price_id !== null
            || $account->commercial_price_quote_id !== null;
    }

    /** No target price or provider cost is exposed in this projection. */
    public function describe(StarlinkAccount $account, ?ProviderSnapshot $snapshot): ?array
    {
        if (! self::applicable($account)) {
            return null;
        }
        $match = ['state' => 'unknown', 'reason' => 'snapshot_missing'];
        if ($snapshot !== null) {
            // The nested snapshot may race a tab/account switch independently
            // of the outer account-context identity. Never compare another line.
            $bound = $this->aliases->resolve($snapshot->aliasEmails())->accountNumber() === (string) $account->account_number
                && $snapshot->providerAccountReference !== null
                && $snapshot->serviceLineAccountReference === $snapshot->providerAccountReference
                && $account->acc_number === $snapshot->providerAccountReference
                && $snapshot->terminal !== null
                && DeviceIdentityComparison::of($account, $snapshot->terminal)->physicalMatch;
            $match = $bound ? $this->resolver->resolve($snapshot, false, $account)
                : ['state' => 'held', 'reason' => 'snapshot_account_mismatch'];
        }
        $matched = $match['state'] === 'matched';
        $id = $matched ? ($match['plan_id'] ?? null) : null;

        return [
            'state' => $match['state'],
            'reason' => $match['reason'] ?? null,
            'commercial_plan_id' => $id,
            'commercial_plan_name' => $matched ? ($match['plan_name'] ?? null) : null,
            'comparison' => ! $matched || $id === null ? 'unknown'
                : ((int) $account->commercial_plan_id === (int) $id ? 'same' : 'different'),
            'mode' => self::mode(),
        ];
    }
}
