<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\PlanChange;

use App\Modules\Accounts\Models\CommercialPlan;
use App\Modules\Accounts\Models\CommercialPlanPrice;
use App\Modules\Accounts\Models\StarlinkAccount;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * Owner-approved bridge for already-linked legacy agreements (2026-11-08):
 * legacy-100gb at USD 65/month and legacy-unlimited at USD 130/month.
 * Never infer another plan from its allowance, assign a custom price, or bind
 * an unlinked account. The selected immutable target version is frozen by ID
 * at completion, using exactly one currently effective approved-price row.
 */
final class LegacyManualCommercialSelection
{
    private const SELL_MINOR = ['100gb' => 6500, 'unlimited' => 13000];

    public static function packageOf(?CommercialPlan $plan): ?string
    {
        if ($plan === null || $plan->configuration_kind !== CommercialPlan::KIND_FIXED) {
            return null;
        }
        foreach (self::SELL_MINOR as $package => $amount) {
            if ($plan->key === 'legacy-'.$package
                && $plan->is_unlimited === ($package === 'unlimited')
                && ($package !== '100gb' || $plan->data_allowance_gb === 100)) {
                return $package;
            }
        }

        return null;
    }

    /** @return array{commercial_plan_id:int,commercial_plan_price_id:int,commercial_price_quote_id:null}|array{} */
    public function fields(StarlinkAccount $account, PlanChangeIntent $intent): array
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Legacy commercial selection belongs to the locked completion transaction.');
        }
        if ($account->commercial_plan_id === null && $account->commercial_plan_price_id === null
            && $account->commercial_price_quote_id === null) {
            return [];
        }
        // Current reads, not a completion transaction's earlier MySQL snapshot.
        // Both directions take the same plan/price order. Shared plan locks
        // block archive/identity edits but permit the pricing writer's FK read;
        // all price rows/ranges are held through the account write, so a version
        // cannot close or appear between validation and binding.
        $plans = CommercialPlan::query()->whereIn('key', ['legacy-100gb', 'legacy-unlimited'])
            ->orderBy('id')->sharedLock()->get();
        $lockedPrices = CommercialPlanPrice::query()->whereIn('commercial_plan_id', $plans->pluck('id'))
            ->orderBy('id')->lockForUpdate()->get();
        $source = $plans->firstWhere('id', $account->commercial_plan_id);
        $sourcePrice = $lockedPrices->firstWhere('id', $account->commercial_plan_price_id);
        if ($account->commercial_price_quote_id !== null
            || self::packageOf($source) !== $intent->currentPackage
            || ! $this->approvedPrice($sourcePrice, $source, $intent->currentPackage)
            || $sourcePrice->effective_from->greaterThan(now())) {
            throw $this->refused();
        }

        $target = $plans->firstWhere('key', 'legacy-'.$intent->targetPackage);
        if (self::packageOf($target) !== $intent->targetPackage
            || $target->status !== CommercialPlan::STATUS_ACTIVE || $target->archived_at !== null
            || ! $target->visible_in_plan_change) {
            throw $this->refused();
        }
        // Take the comparison time after any lock wait. Duplicate current
        // versions refuse, even if both happen to have the approved amount.
        $at = now();
        $prices = $lockedPrices->filter(fn (CommercialPlanPrice $price): bool => (int) $price->commercial_plan_id === (int) $target->id && $price->currency === 'USD'
            && $price->effective_from->lessThanOrEqualTo($at)
            && ($price->effective_to === null || $price->effective_to->greaterThan($at)));
        $price = $prices->count() === 1 ? $prices->first() : null;
        if (! $this->approvedPrice($price, $target, $intent->targetPackage)) {
            throw $this->refused();
        }

        return ['commercial_plan_id' => (int) $target->id,
            'commercial_plan_price_id' => (int) $price->id, 'commercial_price_quote_id' => null];
    }

    private function approvedPrice(?CommercialPlanPrice $price, ?CommercialPlan $plan, ?string $package): bool
    {
        return $price !== null && $plan !== null && isset(self::SELL_MINOR[$package])
            && (int) $price->commercial_plan_id === (int) $plan->id
            && $price->currency === 'USD' && (int) $price->minor_unit_exponent === 2
            && $price->billing_cycle === 'monthly'
            && (int) $price->sell_price_minor === self::SELL_MINOR[$package];
    }

    private function refused(): ValidationException
    {
        return ValidationException::withMessages([
            'status' => 'الباقة أو سعرها لا يطابقان اتفاق الباقات القديمة المعتمد (100 GB بسعر 65$ والمفتوحة بسعر 130$). راجع الربط والسعر قبل الإنهاء؛ لم يُحفَظ أي تغيير.',
        ]);
    }
}
