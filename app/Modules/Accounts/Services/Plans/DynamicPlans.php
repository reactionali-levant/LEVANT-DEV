<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\Plans;

/**
 * The Phase-1 feature gate. Every future CONSUMER of the commercial catalog
 * (the bot, billing, plan-change execution) asks this before reading it; while
 * it is off, the legacy two-plan model stays the source of truth. Catalog
 * ADMINISTRATION does not ask it — the foundation is prepared while dormant.
 */
final class DynamicPlans
{
    public static function enabled(): bool
    {
        return (bool) config('accounts.dynamic_plans_enabled', false);
    }

    /**
     * Whether an automated «تغيير الباقة» write may be sent to Starlink at all —
     * the master kill-switch asked at the top of the execution claim, before any
     * path (legacy or dynamic, immediate or next-cycle, fixed plan or data
     * block). Off by default and INDEPENDENT of `enabled()`: the catalog may be
     * on so plans are offered and filed, while every automated provider write
     * stays refused and the request is completed by hand. Off, a grant already
     * issued still records its real outcome; no new or pending claim writes.
     */
    public static function automatedPlanChangeEnabled(): bool
    {
        return (bool) config('accounts.automated_plan_change_enabled', false);
    }

    /**
     * Whether Plan Change may offer data-block configurations at all. Off by
     * default and independent of the catalog flag (owner, 2026-10-30): the
     * provider write for a block configuration is unproven, so a request for one
     * would be a request nobody can execute. On its own it only lets requests
     * be filed: the execution claim refuses every block configuration unless
     * `dataBlockWritesEnabled()` too.
     */
    public static function configurablePlanChangeEnabled(): bool
    {
        return self::enabled() && (bool) config('accounts.configurable_plan_change_enabled', false);
    }

    /**
     * Whether a data-block configuration may be CLAIMED for a provider write
     * (owner, 2026-10-31): built from M2049's read-only capture, never proven.
     * Requires both flags above; off by default and everywhere until an
     * owner-authorised real-provider validation.
     */
    public static function dataBlockWritesEnabled(): bool
    {
        return self::configurablePlanChangeEnabled() && (bool) config('accounts.data_block_writes_enabled', false);
    }

    /**
     * Whether THIS account may be claimed for one. The flag alone is global;
     * a validation is made on a line the owner names, so the accounts are
     * listed too (`PLANS_DATA_BLOCK_WRITES_ACCOUNTS`) and an empty list
     * allows none — never "all".
     */
    public static function dataBlockWritesEnabledFor(string $accountNumber): bool
    {
        if (! self::dataBlockWritesEnabled() || trim($accountNumber) === '') {
            return false;
        }
        $listed = array_filter(array_map('trim', explode(',', (string) config('accounts.data_block_writes_accounts', ''))), static fn (string $n): bool => $n !== '');

        return in_array(trim($accountNumber), $listed, true);
    }
}
