<?php

declare(strict_types=1);

namespace App\Modules\Accounts\ValueObjects;

use App\Modules\Accounts\Models\StarlinkAccount;

/**
 * The plan LEVANT has RECORDED for an account — never a live reading of
 * Starlink, which only a browser on Starlink's page can make.
 *
 * ## Where it comes from (owner decision, 2026-10-03)
 *
 * 1. `financial_value_amount` mapped through `ProviderPlanValue::packageFor()`
 *    — `FINANCIAL_VALUE`. For an account with no commercial price link, while
 *    the fixed-plan mode is off, Provider Sync writes that amount from
 *    Starlink's own product identity on every live sync, so it is the plan as
 *    of the LAST SYNC. A price-linked account's amount is no longer synced
 *    (`ProviderFixedPlanComparison::isLegacyAmountPreserved()`, 2026-11-10):
 *    it reads as a person, an import or Data Entry last set it, which is what
 *    its commercial plan was linked from.
 * 2. Only when that amount is ABSENT: `starlink_accounts.package`, which the
 *    activation workflow alone writes and nothing refreshes after a change —
 *    `PACKAGE_SNAPSHOT`, shown as such.
 * 3. Otherwise unknown. An amount that is present and is neither LEVANT
 *    figure (95, 0, a typo) is NOT rescued by the column: the amount says
 *    something this table does not know, and a stale column beside it would
 *    contradict it with confidence.
 *
 * Read from the stored value, not the decimal cast: the comparison is integer
 * cents on the text (`MoneyCents`), and the cast turns a value it cannot
 * parse into an exception instead of "unknown".
 *
 * One rule for both readers of an UNLINKED account — the Extension's
 * comparison with the live line (`OperationsAccountContext`) and the
 * plan-change request (`PlanChangeIntentResolver`) — so they cannot disagree
 * about what LEVANT holds. Both read a LINKED account from its commercial
 * plan instead (`COMMERCIAL_PLAN`).
 */
final readonly class StoredPlan
{
    public const FINANCIAL_VALUE = 'financial_value';

    public const PACKAGE_SNAPSHOT = 'package_snapshot';

    /**
     * The package of a LINKED account's commercial plan — the Extension's
     * panel reads a linked account that way (`OperationsAccountContext`), as
     * the plan-change request does; `of()` itself stays the legacy reading,
     * which the backfill compares against the link.
     */
    public const COMMERCIAL_PLAN = 'commercial_plan';

    public const NONE = 'none';

    private function __construct(
        /** `AccountPackage::ONE_HUNDRED_GB`, `AccountPackage::UNLIMITED`, or null when unknown. */
        public ?string $package,
        public string $source,
    ) {}

    public static function of(StarlinkAccount $account): self
    {
        $amount = $account->getAttributes()['financial_value_amount'] ?? null;
        if ($amount !== null && trim((string) $amount) !== '') {
            $package = ProviderPlanValue::packageFor((string) $amount);

            return new self($package, $package === null ? self::NONE : self::FINANCIAL_VALUE);
        }

        $stored = mb_strtolower(trim((string) $account->package));

        return in_array($stored, [AccountPackage::ONE_HUNDRED_GB, AccountPackage::UNLIMITED], true)
            ? new self($stored, self::PACKAGE_SNAPSHOT)
            : new self(null, self::NONE);
    }

    /**
     * LEVANT's manually confirmed state for request filing/reconciliation.
     * Provider readers must continue to use of(): an operator's confirmation
     * is not evidence of what the provider currently serves.
     */
    public static function manualStateOf(StarlinkAccount $account): self
    {
        if ($account->manual_package_confirmed_at === null) {
            return self::of($account);
        }
        $package = mb_strtolower(trim((string) $account->package));

        return in_array($package, [AccountPackage::ONE_HUNDRED_GB, AccountPackage::UNLIMITED], true)
            ? new self($package, 'completion_confirmation')
            : new self(null, self::NONE);
    }

    /** @return array{package: ?string, source: string} */
    public function toArray(): array
    {
        return ['package' => $this->package, 'source' => $this->source];
    }
}
