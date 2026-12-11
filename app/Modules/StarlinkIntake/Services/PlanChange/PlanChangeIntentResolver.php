<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\PlanChange;

use App\Modules\Accounts\Models\CommercialPlan;
use App\Modules\Accounts\Models\CommercialPlanConfiguration;
use App\Modules\Accounts\Models\CommercialPriceQuote;
use App\Modules\Accounts\Models\ProviderSyncRun;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\Plans\DataBlockCurrentConfiguration;
use App\Modules\Accounts\Services\Plans\ProviderPlanIdentity;
use App\Modules\Accounts\ValueObjects\StoredPlan;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use Carbon\CarbonInterface;

/**
 * Resolve current commercial identity from the latest clean provider reading,
 * then the activation snapshot or legacy baseline before any provider read.
 * A dynamic caller explicitly selects a target plan; publication, mapping,
 * price and timing are revalidated at submission and execution. Calls without
 * a target retain the legacy toggle for old requests and flag-OFF callers.
 */
final readonly class PlanChangeIntentResolver
{
    public function __construct(
        private ProviderPlanIdentity $providerPlans,
        private DataBlockCurrentConfiguration $currentConfigurations,
    ) {}

    /**
     * The current commercial plan a PROVIDER reading says the line is on — used
     * by the automated execution claim's guard. Not for the manual flow:
     * `commercialStatePlan()` is.
     */
    public function currentCommercialPlan(StarlinkAccount $account): ?CommercialPlan
    {
        return $this->providerPlans->current($account);
    }

    /**
     * The current commercial plan from LEVANT's OWN record — the account's
     * `commercial_plan_id` (then the legacy baseline), never a provider
     * reading. This is the manual commercial workflow's source of truth, so an
     * unknown provider read cannot block a valid stored plan, and a stale
     * reading of a superseded plan cannot make the NEXT request treat the old
     * plan as current after an operator-confirmed change.
     */
    public function commercialStatePlan(StarlinkAccount $account): ?CommercialPlan
    {
        if ($account->commercial_plan_id !== null) {
            return CommercialPlan::query()->find($account->commercial_plan_id);
        }
        $legacy = $this->currentPackage($account);

        return $legacy === null ? null : CommercialPlan::query()->where('key', 'legacy-'.$legacy)->first();
    }

    public function resolve(StarlinkAccount $account, ?int $targetPlanId = null, ?int $targetConfigurationId = null): ?PlanChangeIntent
    {
        if (config('accounts.dynamic_plans_enabled') && $targetPlanId !== null) {
            // Manual commercial state, not a provider reading (see
            // `commercialStatePlan`). The automated claim keeps its own
            // provider-state guard (`currentCommercialPlan`) independently.
            $current = $this->commercialStatePlan($account);
            $target = CommercialPlan::query()->find($targetPlanId);
            if ($current === null || $target === null) {
                return null;
            }
            // Leaving a data-block plan for ANOTHER plan — "leaving Priority" (to
            // a fixed plan) or Local <-> Global (to another data-block plan) — is
            // not a built transition (owner, DECISIONS); refuse it here
            // regardless of flags. Entering a data-block plan from a fixed one,
            // and a same-plan monthly-block change, are the supported moves.
            if ($current->hasDataBlocks() && $current->id !== $target->id) {
                return null;
            }
            // A data-block change is OFFERED and FILED in the manual flow
            // without the automation gate; the automated WRITE stays refused at
            // the claim (`DynamicPlans::dataBlockWritesEnabled`, which still
            // ANDs `configurablePlanChangeEnabled`), so this never authorises a
            // provider write.
            if ($current->id === $target->id) {
                return $targetConfigurationId === null ? null : $this->configurationChange($account, $current, $targetConfigurationId);
            }

            return PlanChangeIntent::commercial($current, $target);
        }
        $current = $this->currentPackage($account);

        return $current === null ? null : PlanChangeIntent::from($current);
    }

    /**
     * The configuration a data-block account is on, confirmed against the
     * provider pool reading — the AUTOMATED execution's protection
     * (`PlanChangeExecutionService`). The manual flow uses
     * `currentConfigurationFromState()` instead.
     */
    public function currentConfiguration(StarlinkAccount $account, CommercialPlan $plan): ?CommercialPriceQuote
    {
        return $this->currentConfigurations->confirmed($account, $plan);
    }

    /**
     * The configuration from LEVANT's own stored quote alone, for the MANUAL
     * flow — not gated on a provider pool reading agreeing (an unread or stale
     * pool neither hides nor blocks the configuration LEVANT sold).
     */
    public function currentConfigurationFromState(StarlinkAccount $account, CommercialPlan $plan): ?CommercialPriceQuote
    {
        return $this->currentConfigurations->fromAccountState($account, $plan);
    }

    private function configurationChange(StarlinkAccount $account, CommercialPlan $plan, int $targetConfigurationId): ?PlanChangeIntent
    {
        $quote = $this->currentConfigurations->fromAccountState($account, $plan);
        $target = CommercialPlanConfiguration::query()->whereKey($targetConfigurationId)->where('commercial_plan_id', $plan->id)->first();
        if ($quote === null || $target === null || ! $target->isPublishedFor(CommercialPlan::DIRECTION_PLAN_CHANGE)) {
            return null;
        }

        return PlanChangeIntent::configurationChange(
            $plan,
            (int) $quote->commercial_plan_configuration_id,
            (string) $quote->name_snapshot,
            (int) $target->id,
            mb_substr($plan->name_ar.' — '.$target->quantities()->label(), 0, 120),
        );
    }

    /**
     * The intent for the account a stored request names, or null when the
     * request names no account or the account's package is unsupported.
     *
     * A request carries the operational number, which is unique; the
     * submission writer canonicalised it at filing.
     */
    public function forSubmission(IntakeSubmission $submission): ?PlanChangeIntent
    {
        $account = $this->accountOf($submission);

        $target = $submission->payload['target_plan_id'] ?? null;
        $configuration = $submission->payload['target_configuration_id'] ?? null;

        return $account === null ? null : $this->resolve($account, is_int($target) ? $target : null, is_int($configuration) ? $configuration : null);
    }

    /**
     * When LEVANT last brought this account up to date from Starlink — the
     * age of everything `resolve()` reads. Null: never, as far as LEVANT
     * recorded.
     */
    public function lastSyncedAt(StarlinkAccount $account): ?CarbonInterface
    {
        return ProviderSyncRun::lastCleanLiveSyncAt((int) $account->getKey());
    }

    /** The same, for the account a stored request names. */
    public function lastSyncedAtForSubmission(IntakeSubmission $submission): ?CarbonInterface
    {
        $account = $this->accountOf($submission);

        return $account === null ? null : $this->lastSyncedAt($account);
    }

    private function currentPackage(StarlinkAccount $account): ?string
    {
        if ($account->commercial_plan_id !== null) {
            return LegacyManualCommercialSelection::packageOf(CommercialPlan::query()->find($account->commercial_plan_id));
        }

        return StoredPlan::manualStateOf($account)->package;
    }

    private function accountOf(IntakeSubmission $submission): ?StarlinkAccount
    {
        $number = trim((string) $submission->identifier_value);
        if ($submission->identifier_type !== 'account_number' || $number === '') {
            return null;
        }

        return StarlinkAccount::query()->where('account_number', $number)->first();
    }
}
