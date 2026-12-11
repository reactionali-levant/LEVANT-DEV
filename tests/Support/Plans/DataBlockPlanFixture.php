<?php

declare(strict_types=1);

namespace Tests\Support\Plans;

use App\Models\User;
use App\Modules\Accounts\Models\CommercialPlan;
use App\Modules\Accounts\Models\CommercialPlanConfiguration;
use App\Modules\Accounts\Models\CommercialPlanProductMap;
use App\Modules\Accounts\Models\CommercialPriceQuote;
use App\Modules\Accounts\Models\ProviderProduct;
use App\Modules\Accounts\Services\Plans\CommercialCatalogQuery;
use App\Modules\Accounts\Services\Plans\ConfigurationPriceService;
use App\Modules\Accounts\Services\Plans\CustomerPlanSelection;
use App\Modules\Accounts\Services\Plans\PlanCatalogService;
use App\Modules\Accounts\Services\Plans\PlanConfigurationService;
use App\Modules\Accounts\Services\Plans\PlanPricingService;
use App\Modules\Accounts\Services\Plans\PlanProviderMappingService;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Console\GrantExplicitPermissionCommand;
use Illuminate\Support\Carbon;

/**
 * A `data_blocks` plan the way an administrator would build one: created,
 * mapped to a classified data-block base SKU, given block rules, activated and
 * made visible. The block limits are arguments, not the 0–9 / 0–40 seen on one
 * provider screen — tests pick their own.
 */
trait DataBlockPlanFixture
{
    private ?User $planManagerUser = null;

    protected function planManager(): User
    {
        if ($this->planManagerUser !== null) {
            return $this->planManagerUser;
        }
        $user = User::factory()->create(['email' => 'plans-manager-'.uniqid().'@plans.test']);
        app(PlatformPermissionService::class)->bootstrapGrant($user->fresh(), PlatformPermissionService::PLANS_MANAGE, new GrantExplicitPermissionCommand);

        return $this->planManagerUser = $user->fresh();
    }

    protected function classifiedProduct(string $productId, string $type = ProviderProduct::TYPE_SUBSCRIPTION_PLAN): ProviderProduct
    {
        $product = ProviderProduct::create([
            'product_id' => $productId,
            'region_code' => strtoupper(substr($productId, 0, 2)),
            'currency' => 'EUR',
            'product_type' => $type,
            'is_unlimited' => false,
        ]);
        $product->forceFill(['classified_by_user_id' => $this->planManager()->id, 'classified_at' => now()])->save();

        return $product->fresh();
    }

    /**
     * @param  array<int,array{0:int,1:int}>  $rules  size (GB) => [min, max]
     */
    protected function dataBlockPlan(
        string $key = 'local-priority',
        string $pricingMethod = CommercialPlan::PRICING_COMPONENT,
        array $rules = [50 => [0, 9], 500 => [0, 40]],
        int $minTotalBlocks = 1,
        bool $newActivation = true,
        bool $planChange = true,
        string $productId = 'cy-priority-local-test',
    ): CommercialPlan {
        $manager = $this->planManager();
        $plan = app(PlanCatalogService::class)->createPlan($manager, [
            'key' => $key,
            'name_ar' => $key === 'local-priority' ? 'أولوية محلية' : 'باقة '.$key,
            'configuration_kind' => CommercialPlan::KIND_DATA_BLOCKS,
            'pricing_method' => $pricingMethod,
            'min_total_blocks' => $minTotalBlocks,
            'visible_in_new_activation' => $newActivation,
            'visible_in_plan_change' => $planChange,
        ]);
        // A data-block plan's subscription is its base product — a Priority
        // line's access fee (M2049) — never a fixed plan's SKU.
        app(PlanProviderMappingService::class)->addMapping($manager, $plan, $this->classifiedProduct($productId, ProviderProduct::TYPE_DATA_BLOCK_BASE), [
            'direction' => CommercialPlanProductMap::DIRECTION_BOTH,
        ]);
        foreach ($rules as $size => [$min, $max]) {
            app(PlanConfigurationService::class)->setBlockRule($manager, $plan, [
                'block_size_gb' => $size, 'min_quantity' => $min, 'max_quantity' => $max,
            ]);
        }

        return app(PlanCatalogService::class)->activate($manager, $plan)->fresh();
    }

    /** @param array<int,int> $quantities */
    protected function publishedConfiguration(CommercialPlan $plan, array $quantities, bool $newActivation = true, bool $planChange = false): CommercialPlanConfiguration
    {
        $configuration = app(PlanConfigurationService::class)->createConfiguration($this->planManager(), $plan, $quantities);

        return app(PlanConfigurationService::class)->updateConfiguration($this->planManager(), $configuration, [
            'published_new_activation' => $newActivation,
            'published_plan_change' => $planChange,
        ]);
    }

    protected function basePrice(CommercialPlan $plan, string $sell, string $currency = 'USD', ?Carbon $from = null): void
    {
        app(PlanPricingService::class)->addPriceVersion($this->planManager(), $plan, array_filter([
            'currency' => $currency, 'sell_price' => $sell, 'effective_from' => $from,
        ], static fn ($v): bool => $v !== null));
    }

    protected function blockPrice(CommercialPlan $plan, int $size, string $unit, string $currency = 'USD', ?Carbon $from = null): void
    {
        app(ConfigurationPriceService::class)->addBlockPriceVersion($this->planManager(), $plan, array_filter([
            'block_size_gb' => $size, 'currency' => $currency, 'unit_sell_price' => $unit, 'effective_from' => $from,
        ], static fn ($v): bool => $v !== null));
    }

    protected function fixedConfigurationPrice(CommercialPlanConfiguration $configuration, string $sell, string $currency = 'USD', ?Carbon $from = null): void
    {
        app(ConfigurationPriceService::class)->addConfigurationPriceVersion($this->planManager(), $configuration, array_filter([
            'currency' => $currency, 'sell_price' => $sell, 'effective_from' => $from,
        ], static fn ($v): bool => $v !== null));
    }

    /**
     * A component-priced Local Priority (base 40, 50GB 20, 500GB 100 USD) with
     * one published configuration, and the New Activation selection for it as
     * the filing writes it — frozen into its quote.
     *
     * @param  array<int,int>  $quantities
     * @return array{selection:array<string,mixed>,quote:CommercialPriceQuote}
     */
    protected function frozenActivationSelection(array $quantities = [50 => 2, 500 => 1], string $key = 'local-priority', string $productId = 'cy-priority-local-test'): array
    {
        $previous = config('accounts.dynamic_plans_enabled');
        config(['accounts.dynamic_plans_enabled' => true]);
        $plan = $this->dataBlockPlan(key: $key, productId: $productId);
        $this->basePrice($plan, '40.00');
        $this->blockPrice($plan, 50, '20.00');
        $this->blockPrice($plan, 500, '100.00');
        $configuration = $this->publishedConfiguration($plan, $quantities);
        $offer = collect(app(CommercialCatalogQuery::class)->configurationOffersAnyRegion('new_activation', 'USD'))
            ->firstWhere('configuration.id', $configuration->id);
        $selection = app(CustomerPlanSelection::class);
        $snapshot = $selection->configurationSnapshot($plan->id, $configuration->id, $offer['price']['pricing_token'], 'new_activation', 'USD');
        $frozen = $selection->freezeConfiguration($snapshot, 'new_activation', 'USD');
        config(['accounts.dynamic_plans_enabled' => $previous]);

        return ['selection' => $frozen, 'quote' => CommercialPriceQuote::query()->findOrFail($frozen['quote_id'])];
    }
}
