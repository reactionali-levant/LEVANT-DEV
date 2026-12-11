<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Database\Seeders;

use App\Modules\Accounts\Models\CommercialPlan;
use App\Modules\Accounts\Models\CommercialPlanPrice;
use App\Modules\Accounts\Models\CommercialPlanProductMap;
use App\Modules\Accounts\Models\ProviderProduct;
use App\Modules\Accounts\ValueObjects\MinorUnits;
use App\Modules\Accounts\ValueObjects\ProviderPlanValue;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Represents today's two plans — 100 GB and Unlimited — in the new catalog,
 * WITHOUT becoming the source of truth: `PLANS_DYNAMIC_CATALOG_ENABLED` stays
 * off, so nothing customer-facing reads any of this. It exists so the dormant
 * foundation mirrors reality.
 *
 * Fully idempotent: every row is keyed and re-run safely. The provider products
 * and their plan mappings are derived from `ProviderPlanValue::knownProductIds()`
 * — the live provider-write allow-list — so no SKU is invented and the regions
 * (cy-/gr-) come from the ids themselves, never assumed to be shared.
 *
 * The owner confirmed the legacy figures (65/130) are USD. Amounts stay numeric
 * and currency remains a separate column. Existing rows are not rewritten: the
 * seeded USD price is created only when a legacy plan has no price history.
 */
final class LegacyPlansCatalogSeeder extends Seeder
{
    public function run(): void
    {
        DB::transaction(function (): void {
            $plans = [
                ProviderPlanValue::ONE_HUNDRED_GB => $this->plan('legacy-100gb', '100 GB', false, 100, ProviderPlanValue::ONE_HUNDRED_GB),
                ProviderPlanValue::UNLIMITED => $this->plan('legacy-unlimited', 'غير محدود', true, null, ProviderPlanValue::UNLIMITED),
            ];

            foreach (ProviderPlanValue::knownProductIds() as $productId => $amount) {
                $plan = $plans[$amount] ?? null;
                if ($plan === null) {
                    continue; // An amount the seeder does not model — never guessed.
                }
                $region = strtoupper(substr($productId, 0, 2));
                $product = ProviderProduct::query()->updateOrCreate(
                    ['product_id' => $productId, 'region_code' => $region],
                    [
                        'product_type' => ProviderProduct::TYPE_SUBSCRIPTION_PLAN,
                        'is_standby' => false,
                        'is_unlimited' => $amount === ProviderPlanValue::UNLIMITED,
                        'data_allowance_gb' => $amount === ProviderPlanValue::ONE_HUNDRED_GB ? 100 : null,
                    ],
                );
                // Direction 'both': the legacy plans serve change and activation.
                CommercialPlanProductMap::query()->firstOrCreate(
                    [
                        'provider_product_id' => $product->id,
                        'region_code' => $region,
                        'direction' => CommercialPlanProductMap::DIRECTION_BOTH,
                        'account_constraint' => null,
                    ],
                    ['commercial_plan_id' => $plan->id],
                );
            }
        });
    }

    private function plan(string $key, string $nameAr, bool $isUnlimited, ?int $allowanceGb, string $legacyAmount): CommercialPlan
    {
        $plan = CommercialPlan::query()->where('key', $key)->first();
        if ($plan === null) {
            $plan = new CommercialPlan;
            $plan->fill([
                'key' => $key,
                'name_ar' => $nameAr,
                'data_allowance_gb' => $allowanceGb,
                'is_unlimited' => $isUnlimited,
                'visible_in_new_activation' => true,
                'visible_in_plan_change' => true,
                'sort_order' => $isUnlimited ? 20 : 10,
            ]);
            // Active, because these ARE the live plans — not a draft import.
            $plan->forceFill(['status' => CommercialPlan::STATUS_ACTIVE, 'archived_at' => null])->save();
        }

        // The initial legacy price, once, matching the confirmed USD 65/130.
        // A later version is added by the service; an existing history is never
        // reinterpreted or backfilled by this idempotent bootstrap.
        if ($plan->prices()->count() === 0) {
            $price = new CommercialPlanPrice;
            $price->fill([
                'commercial_plan_id' => $plan->id,
                'currency' => 'USD',
                'minor_unit_exponent' => 2,
                'sell_price_minor' => MinorUnits::toMinor($legacyAmount, 2),
                'cost_minor' => null,
                'billing_cycle' => 'monthly',
                'effective_from' => Carbon::create(2026, 1, 1, 0, 0, 0, 'UTC'),
                'effective_to' => null,
            ]);
            $price->save();
        }

        return $plan;
    }
}
