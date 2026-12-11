<?php

declare(strict_types=1);

namespace Tests\Feature\Plans;

use App\Models\User;
use App\Modules\Accounts\Models\CommercialBlockPrice;
use App\Modules\Accounts\Models\CommercialConfigurationPrice;
use App\Modules\Accounts\Models\CommercialPlan;
use App\Modules\Accounts\Models\CommercialPlanBlockRule;
use App\Modules\Accounts\Models\CommercialPlanConfiguration;
use App\Modules\Accounts\Models\CommercialPriceQuote;
use App\Modules\Accounts\Models\ProviderProduct;
use App\Modules\Accounts\Services\Plans\CommercialCatalogQuery;
use App\Modules\Accounts\Services\Plans\ConfigurationPriceService;
use App\Modules\Accounts\Services\Plans\ConfigurationQuoter;
use App\Modules\Accounts\Services\Plans\CustomerPlanSelection;
use App\Modules\Accounts\Services\Plans\DynamicPlans;
use App\Modules\Accounts\Services\Plans\PlanCatalogException;
use App\Modules\Accounts\Services\Plans\PlanCatalogService;
use App\Modules\Accounts\Services\Plans\PlanConfigurationService;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Platform\Audit\AuditEvent;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\Support\Plans\DataBlockPlanFixture;
use Tests\TestCase;

/**
 * Data-block configurations and LEVANT's two pricing methods (owner,
 * 2026-10-30): a fixed final price per configuration, or base + blocks from
 * administrator-entered component prices — where a configuration's own fixed
 * price REPLACES the formula and is never added to it. Every figure is a
 * LEVANT selling price; nothing reads the provider's.
 */
final class DataBlockConfigurationPricingTest extends TestCase
{
    use DataBlockPlanFixture;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['accounts.dynamic_plans_enabled' => true]);
    }

    private function quoter(): ConfigurationQuoter
    {
        return app(ConfigurationQuoter::class);
    }

    private function catalog(): CommercialCatalogQuery
    {
        return app(CommercialCatalogQuery::class);
    }

    /** @return list<array<string,mixed>> */
    private function newActivationOffers(string $currency = 'USD'): array
    {
        return $this->catalog()->configurationOffersAnyRegion(CommercialPlan::DIRECTION_NEW_ACTIVATION, $currency);
    }

    private function componentPlan(): CommercialPlan
    {
        $plan = $this->dataBlockPlan();
        $this->basePrice($plan, '40.00');
        $this->blockPrice($plan, 50, '20.00');
        $this->blockPrice($plan, 500, '100.00');

        return $plan;
    }

    public function test_the_component_formula_adds_the_base_to_each_block_line(): void
    {
        $plan = $this->componentPlan();
        $mixed = $this->publishedConfiguration($plan, [500 => 1, 50 => 2]);

        $priced = $this->quoter()->price($mixed, 'USD');

        // 40 + 2×20 + 1×100 — integer cents, no tax, no provider figure.
        $this->assertSame(18000, $priced->finalSellPriceMinor);
        $this->assertSame(CommercialPriceQuote::BASIS_COMPONENT_FORMULA, $priced->basis);
        $this->assertSame(['base', 'block', 'block'], array_column($priced->components, 'kind'));
        $this->assertSame([4000, 4000, 10000], array_column($priced->components, 'line_sell_price_minor'));
        $this->assertSame([1, 2, 1], array_column($priced->components, 'quantity'));
        $this->assertSame('50x2+500x1', $mixed->blocks_key);
        $this->assertSame(600, $mixed->total_data_gb);
        $this->assertSame('أولوية محلية — 2×50GB + 1×500GB', $priced->nameAr());
    }

    public function test_a_zero_quantity_size_needs_no_block_price(): void
    {
        $plan = $this->dataBlockPlan();
        $this->basePrice($plan, '40.00');
        $this->blockPrice($plan, 50, '20.00');
        // No 500GB price at all: a configuration that carries no 500GB block is
        // still fully priced; one that carries one is not for sale.
        $only50 = $this->publishedConfiguration($plan, [50 => 3, 500 => 0]);
        $with500 = $this->publishedConfiguration($plan, [500 => 1]);

        $this->assertSame(10000, $this->quoter()->price($only50, 'USD')->finalSellPriceMinor);
        $this->assertSame([$only50->id], array_column(array_column($this->newActivationOffers(), 'configuration'), 'id'));
        $this->assertRefused('configuration_unpriced', fn () => $this->quoter()->price($with500, 'USD'));
    }

    public function test_the_fixed_method_sells_only_the_configuration_price_and_never_the_formula(): void
    {
        $plan = $this->dataBlockPlan(pricingMethod: CommercialPlan::PRICING_FIXED);
        // Component prices exist but the fixed method must not read them.
        $this->basePrice($plan, '40.00');
        $this->blockPrice($plan, 50, '20.00');
        $priced = $this->publishedConfiguration($plan, [50 => 2]);
        $unpriced = $this->publishedConfiguration($plan, [50 => 1]);
        $this->fixedConfigurationPrice($priced, '90.00');

        $quote = $this->quoter()->price($priced, 'USD');
        $this->assertSame(9000, $quote->finalSellPriceMinor);
        $this->assertSame(CommercialPriceQuote::BASIS_FIXED_PRICE, $quote->basis);
        $this->assertSame([], $quote->components);
        // A configuration with no fixed price is not for sale on a fixed plan —
        // it does not fall back to the formula.
        $this->assertRefused('configuration_unpriced', fn () => $this->quoter()->price($unpriced, 'USD'));
        $this->assertSame([$priced->id], array_column(array_column($this->newActivationOffers(), 'configuration'), 'id'));
    }

    public function test_a_fixed_override_replaces_the_formula_and_is_never_added_to_it(): void
    {
        $plan = $this->componentPlan();
        $override = $this->publishedConfiguration($plan, [50 => 2]);
        $formula = $this->publishedConfiguration($plan, [50 => 1]);
        $this->fixedConfigurationPrice($override, '75.00');

        // The formula would say 40 + 2×20 = 80; the override says 75 — the
        // whole price, never 80 + 75.
        $this->assertSame(7500, $this->quoter()->price($override, 'USD')->finalSellPriceMinor);
        $this->assertSame(CommercialPriceQuote::BASIS_FIXED_PRICE, $this->quoter()->price($override, 'USD')->basis);
        // Control: the configuration without an override still uses the formula.
        $this->assertSame(6000, $this->quoter()->price($formula, 'USD')->finalSellPriceMinor);
        $this->assertSame(CommercialPriceQuote::BASIS_COMPONENT_FORMULA, $this->quoter()->price($formula, 'USD')->basis);
    }

    public function test_quantities_outside_the_administrators_rules_are_refused(): void
    {
        $plan = $this->dataBlockPlan(rules: [50 => [0, 9], 500 => [0, 40]], minTotalBlocks: 1);

        // The maximum itself is allowed — and nothing above it.
        $this->assertSame('50x9', $this->publishedConfiguration($plan, [50 => 9])->blocks_key);
        $this->assertSame('500x40', $this->publishedConfiguration($plan, [500 => 40])->blocks_key);
        $this->assertRefused('configuration_quantity_above_maximum', fn () => $this->publishedConfiguration($plan, [50 => 10]));
        $this->assertRefused('configuration_quantity_above_maximum', fn () => $this->publishedConfiguration($plan, [500 => 41]));
        // At least one block, as this administrator configured it.
        $this->assertRefused('configuration_total_below_minimum', fn () => $this->publishedConfiguration($plan, []));
        $this->assertRefused('configuration_total_below_minimum', fn () => $this->publishedConfiguration($plan, [50 => 0, 500 => 0]));
        $this->assertRefused('configuration_block_size_unknown', fn () => $this->publishedConfiguration($plan, [100 => 1]));
        foreach ([[50 => -1], [50 => '2.5'], [50 => 'two'], ['abc' => 1], [0 => 1]] as $malformed) {
            $this->assertRefused('block_quantities_invalid', fn () => $this->publishedConfiguration($plan, $malformed));
        }
    }

    public function test_limits_are_the_administrators_not_the_screenshot(): void
    {
        // Another plan, other limits: 12 × 50GB is valid here although the
        // observed Local Priority screen stopped at 9.
        $global = $this->dataBlockPlan(key: 'global-priority', rules: [50 => [0, 12]], minTotalBlocks: 1, productId: 'cy-priority-global-test');

        $this->assertSame('50x12', $this->publishedConfiguration($global, [50 => 12])->blocks_key);
        // Until 2026-10-31 a minimum of 0 let this plan publish `none`, a
        // configuration with no block. Starlink takes no Priority line
        // without a recurring block, so that limit is not the administrator's
        // to lift: `test_a_configuration_without_any_block_is_never_sold`.
        $this->assertRefused('configuration_total_below_minimum', fn () => $this->publishedConfiguration($global, []));
    }

    /**
     * At least one recurring block in total, at every boundary: the plan's
     * minimum, a configuration's creation and publication, and every quote —
     * for a plan saved with a minimum of 0 before the rule, too. A size may
     * still be zero.
     */
    public function test_a_configuration_without_any_block_is_never_sold(): void
    {
        // The plan's minimum: 0 is refused at creation and at an edit.
        $this->assertRefused('plan_min_total_blocks_invalid', fn () => $this->dataBlockPlan(key: 'zero-minimum', minTotalBlocks: 0, productId: 'cy-priority-zero-test'));
        $plan = $this->componentPlan();
        $this->assertRefused('plan_min_total_blocks_invalid', fn () => app(PlanCatalogService::class)->updatePlan($this->planManager(), $plan, ['min_total_blocks' => 0]));
        $this->assertSame(1, $plan->fresh()->min_total_blocks);

        // One zero size is fine; every size zero is not.
        $sold = $this->publishedConfiguration($plan, [50 => 0, 500 => 1]);
        $this->assertSame('500x1', $sold->blocks_key);
        $this->assertRefused('configuration_total_below_minimum', fn () => $this->publishedConfiguration($plan, [50 => 0, 500 => 0]));

        // A plan stored with a minimum of 0 before the rule: an empty
        // configuration is still refused at creation, at publication and in
        // every quote, so it is never offered or filed.
        $plan->forceFill(['min_total_blocks' => 0])->saveQuietly();
        $this->assertRefused('configuration_total_below_minimum', fn () => app(PlanConfigurationService::class)->createConfiguration($this->planManager(), $plan->fresh(), []));
        $empty = CommercialPlanConfiguration::query()->forceCreate([
            'commercial_plan_id' => $plan->id, 'blocks_key' => 'none', 'block_quantities' => [], 'total_data_gb' => 0,
            'published_new_activation' => false, 'published_plan_change' => false, 'sort_order' => 0,
        ]);
        $this->assertRefused('configuration_total_below_minimum', fn () => app(PlanConfigurationService::class)->updateConfiguration($this->planManager(), $empty, ['published_new_activation' => true]));
        $empty->forceFill(['published_new_activation' => true])->saveQuietly();
        $this->assertRefused('configuration_total_below_minimum', fn () => $this->quoter()->price($empty->fresh(), 'USD'));
        $this->assertNotContains($empty->id, array_column(array_column($this->newActivationOffers(), 'configuration'), 'id'));
        // Control: the plan's real configuration is still sold.
        $this->assertContains($sold->id, array_column(array_column($this->newActivationOffers(), 'configuration'), 'id'));
    }

    public function test_a_rule_tightened_after_publication_withdraws_the_offer(): void
    {
        $plan = $this->componentPlan();
        $configuration = $this->publishedConfiguration($plan, [50 => 5]);
        $this->assertCount(1, $this->newActivationOffers());

        app(PlanConfigurationService::class)->setBlockRule($this->planManager(), $plan, ['block_size_gb' => 50, 'min_quantity' => 0, 'max_quantity' => 4]);

        $this->assertSame([], $this->newActivationOffers());
        $this->assertRefused('configuration_quantity_above_maximum', fn () => $this->quoter()->price($configuration, 'USD'));
        // Re-publishing is refused while the rules forbid it; withdrawing is not.
        $this->assertRefused('configuration_quantity_above_maximum', fn () => app(PlanConfigurationService::class)->updateConfiguration($this->planManager(), $configuration, ['published_plan_change' => true]));
        app(PlanConfigurationService::class)->updateConfiguration($this->planManager(), $configuration, ['published_new_activation' => false]);
        $this->assertFalse($configuration->fresh()->published_new_activation);
    }

    public function test_a_plan_without_a_minimum_sells_nothing(): void
    {
        $plan = $this->componentPlan();
        $configuration = $this->publishedConfiguration($plan, [50 => 1]);
        CommercialPlan::query()->whereKey($plan->id)->update(['min_total_blocks' => null]);

        $this->assertSame([], $this->newActivationOffers());
        $this->assertRefused('configuration_rules_incomplete', fn () => $this->quoter()->price($configuration, 'USD'));
    }

    public function test_one_combination_is_one_row_whatever_the_order(): void
    {
        $plan = $this->dataBlockPlan();
        $this->publishedConfiguration($plan, [50 => 2, 500 => 1]);

        $this->assertRefused('configuration_duplicate', fn () => $this->publishedConfiguration($plan, [500 => 1, 50 => 2]));
        $this->assertSame(1, CommercialPlanConfiguration::query()->count());
    }

    public function test_only_published_configurations_of_active_visible_plans_are_offered(): void
    {
        $plan = $this->componentPlan();
        $published = $this->publishedConfiguration($plan, [50 => 1]);
        $this->publishedConfiguration($plan, [50 => 2], newActivation: false);

        $this->assertSame([$published->id], array_column(array_column($this->newActivationOffers(), 'configuration'), 'id'));

        app(PlanCatalogService::class)->disable($this->planManager(), $plan);
        $this->assertSame([], $this->newActivationOffers());
    }

    public function test_an_offer_carries_the_final_price_and_token_but_no_components_or_provider_figures(): void
    {
        $plan = $this->componentPlan();
        $this->publishedConfiguration($plan, [50 => 2]);
        ProviderProduct::query()->update(['reference_price_minor' => 2500]);

        $offer = $this->newActivationOffers()[0];

        $this->assertSame(['plan', 'configuration', 'price', 'timing_options'], array_keys($offer));
        $this->assertSame(['currency', 'minor_unit_exponent', 'sell_price_minor', 'pricing_token'], array_keys($offer['price']));
        $this->assertSame(8000, $offer['price']['sell_price_minor']);
        $this->assertSame([['block_size_gb' => 50, 'quantity' => 2]], $offer['configuration']['blocks']);
        $encoded = json_encode($offer);
        foreach (['components', 'reference_price', 'cost', 'product_id', 'base_price_id', '2500'] as $absent) {
            $this->assertStringNotContainsString($absent, (string) $encoded);
        }
    }

    public function test_a_data_block_plan_is_never_sold_through_the_single_price_offers(): void
    {
        $plan = $this->componentPlan();
        $this->publishedConfiguration($plan, [50 => 1]);

        // Its commercial_plan_prices row is the BASE price; offering it as the
        // plan's price would sell the base without its blocks.
        $this->assertSame([], $this->catalog()->customerOffersAnyRegion(CommercialPlan::DIRECTION_NEW_ACTIVATION, 'USD'));
        $this->assertSame([], $this->catalog()->offer(CommercialPlan::DIRECTION_NEW_ACTIVATION, 'USD', 'CY'));
        $this->assertNull(app(CustomerPlanSelection::class)->snapshot($plan->id, (int) $plan->prices()->value('id'), CommercialPlan::DIRECTION_NEW_ACTIVATION, 'USD'));
        // Control: the configuration route still offers it.
        $this->assertCount(1, $this->newActivationOffers());
    }

    public function test_a_component_in_another_currency_leaves_the_configuration_unpriced_without_conversion(): void
    {
        $plan = $this->dataBlockPlan();
        $this->basePrice($plan, '40.00');
        $this->blockPrice($plan, 50, '18.00', 'EUR');
        $configuration = $this->publishedConfiguration($plan, [50 => 1]);

        $this->assertRefused('configuration_unpriced', fn () => $this->quoter()->price($configuration, 'USD'));
        $this->assertSame([], $this->newActivationOffers('USD'));
        // EUR has the block but no base price: not priced either. Nothing is
        // converted or borrowed across currencies.
        $this->assertRefused('configuration_unpriced', fn () => $this->quoter()->price($configuration, 'EUR'));

        $this->basePrice($plan, '35.00', 'EUR');
        $this->assertSame(5300, $this->quoter()->price($configuration, 'EUR')->finalSellPriceMinor);
        $this->assertSame([], $this->newActivationOffers('USD'), 'an EUR price must never price a USD offer');
    }

    public function test_a_revision_changes_the_token_and_a_stale_or_forged_token_is_refused(): void
    {
        $plan = $this->componentPlan();
        $configuration = $this->publishedConfiguration($plan, [50 => 2]);
        $shown = $this->newActivationOffers()[0]['price']['pricing_token'];
        $selection = app(CustomerPlanSelection::class);

        $this->assertNull($selection->configurationSnapshot($plan->id, $configuration->id, str_repeat('0', 64), 'new_activation', 'USD'), 'a forged token was accepted');
        $this->assertNotNull($selection->configurationSnapshot($plan->id, $configuration->id, $shown, 'new_activation', 'USD'));

        $this->blockPrice($plan, 50, '25.00', 'USD', Carbon::now()->addSecond());
        $this->travel(2)->seconds();

        $this->assertNull($selection->configurationSnapshot($plan->id, $configuration->id, $shown, 'new_activation', 'USD'), 'a price that moved was filed at the old token');
        $this->assertSame(9000, $this->newActivationOffers()[0]['price']['sell_price_minor']);
    }

    public function test_a_frozen_quote_keeps_its_figure_and_can_neither_change_nor_be_deleted(): void
    {
        $plan = $this->componentPlan();
        $configuration = $this->publishedConfiguration($plan, [50 => 2, 500 => 1]);
        $selection = app(CustomerPlanSelection::class);
        $offer = $this->newActivationOffers()[0];
        $snapshot = $selection->configurationSnapshot($plan->id, $configuration->id, $offer['price']['pricing_token'], 'new_activation', 'USD');
        $frozen = $selection->freezeConfiguration($snapshot, 'new_activation', 'USD');
        $quote = CommercialPriceQuote::query()->findOrFail($frozen['quote_id']);

        $this->assertSame(18000, $quote->final_sell_price_minor);
        $this->assertSame([50 => 2, 500 => 1], $quote->block_quantities);
        $this->assertSame(CommercialPriceQuote::BASIS_COMPONENT_FORMULA, $quote->pricing_basis);
        $this->assertCount(3, $quote->components);
        $this->assertSame('أولوية محلية — 2×50GB + 1×500GB', $quote->name_snapshot);

        // Every price moves afterwards; the quote does not.
        $later = Carbon::now()->addSecond();
        $this->basePrice($plan, '45.00', 'USD', $later);
        $this->blockPrice($plan, 50, '30.00', 'USD', $later);
        $this->fixedConfigurationPrice($configuration, '99.00', 'USD', $later);
        $this->travel(2)->seconds();
        $this->assertSame(9900, $this->quoter()->price($configuration, 'USD')->finalSellPriceMinor);
        $this->assertSame(18000, $quote->fresh()->final_sell_price_minor);

        $quote->final_sell_price_minor = 1;
        $this->assertRuntime('commercial_price_quote_immutable', fn () => $quote->save());
        $this->assertRuntime('commercial_price_quote_undeletable', fn () => $quote->fresh()->delete());
        $this->assertSame(18000, $quote->fresh()->final_sell_price_minor);
    }

    public function test_freezing_refuses_a_selection_whose_price_moved_and_writes_nothing(): void
    {
        $plan = $this->componentPlan();
        $configuration = $this->publishedConfiguration($plan, [50 => 2]);
        $selection = app(CustomerPlanSelection::class);
        $snapshot = $selection->configurationSnapshot($plan->id, $configuration->id, $this->newActivationOffers()[0]['price']['pricing_token'], 'new_activation', 'USD');

        $this->blockPrice($plan, 50, '21.00', 'USD', Carbon::now()->addSecond());
        $this->travel(2)->seconds();

        $this->assertNull($selection->freezeConfiguration($snapshot, 'new_activation', 'USD'));
        $this->assertNull($selection->freezeConfiguration([...$snapshot, 'sell_price_minor' => 1], 'new_activation', 'USD'));
        $this->assertSame(0, CommercialPriceQuote::query()->count());
    }

    public function test_price_versions_are_append_only(): void
    {
        $plan = $this->componentPlan();
        $configuration = $this->publishedConfiguration($plan, [50 => 1]);
        $this->fixedConfigurationPrice($configuration, '50.00');
        $block = CommercialBlockPrice::query()->firstOrFail();
        $fixed = CommercialConfigurationPrice::query()->firstOrFail();

        $block->unit_sell_price_minor = 1;
        $this->assertRuntime('commercial_block_prices_immutable: unit_sell_price_minor', fn () => $block->save());
        $fixed->sell_price_minor = 1;
        $this->assertRuntime('commercial_configuration_prices_immutable: sell_price_minor', fn () => $fixed->save());
        $this->assertRuntime('commercial_block_prices_undeletable', fn () => $block->fresh()->delete());
        $this->assertRuntime('commercial_configuration_prices_undeletable', fn () => $fixed->fresh()->delete());

        // A revision closes the open version once; that close cannot move.
        $this->blockPrice($plan, 50, '22.00', 'USD', Carbon::now()->addMinute());
        $closed = $block->fresh();
        $this->assertNotNull($closed->effective_to);
        $closed->effective_to = Carbon::now()->addHour();
        $this->assertRuntime('commercial_block_prices_immutable: effective_to', fn () => $closed->save());
        $this->assertRefused('price_overlap', fn () => $this->blockPrice($plan, 50, '23.00', 'USD', Carbon::now()->subDay()));
    }

    public function test_the_database_holds_one_open_version_per_key(): void
    {
        $plan = $this->componentPlan();
        $configuration = $this->publishedConfiguration($plan, [50 => 1]);
        $this->fixedConfigurationPrice($configuration, '50.00');

        $this->expectException(UniqueConstraintViolationException::class);
        CommercialBlockPrice::query()->create([
            'commercial_plan_id' => $plan->id, 'block_size_gb' => 50, 'currency' => 'USD',
            'minor_unit_exponent' => 2, 'unit_sell_price_minor' => 1, 'effective_from' => now(),
        ]);
    }

    public function test_the_database_holds_one_open_fixed_price_per_configuration_and_currency(): void
    {
        $plan = $this->componentPlan();
        $configuration = $this->publishedConfiguration($plan, [50 => 1]);
        $this->fixedConfigurationPrice($configuration, '50.00');

        $this->expectException(UniqueConstraintViolationException::class);
        CommercialConfigurationPrice::query()->create([
            'commercial_plan_configuration_id' => $configuration->id, 'currency' => 'USD',
            'minor_unit_exponent' => 2, 'sell_price_minor' => 1, 'effective_from' => now(),
        ]);
    }

    public function test_a_total_beyond_the_stored_range_is_refused_by_name(): void
    {
        $plan = $this->dataBlockPlan(rules: [1_000_000 => [0, 10_000]], minTotalBlocks: 1);

        $this->assertRefused('block_quantities_invalid', fn () => $this->publishedConfiguration($plan, [1_000_000 => 10_000]));
        // Control: the same size within range is created.
        $this->assertSame(4_000_000_000, $this->publishedConfiguration($plan, [1_000_000 => 4_000])->total_data_gb);
    }

    public function test_a_publication_change_is_audited_with_what_it_became(): void
    {
        $plan = $this->componentPlan();
        $configuration = $this->publishedConfiguration($plan, [50 => 1]);

        app(PlanConfigurationService::class)->updateConfiguration($this->planManager(), $configuration, ['published_new_activation' => false, 'sort_order' => 7]);

        $row = AuditEvent::query()->where('action', 'plan.configuration_updated')->latest('id')->firstOrFail();
        $this->assertSame([false, false, 7], [$row->metadata['published_new_activation'], $row->metadata['published_plan_change'], $row->metadata['sort_order']]);
        $this->assertEqualsCanonicalizing(['published_new_activation', 'sort_order'], $row->metadata['fields']);
    }

    public function test_money_is_validated_and_an_overflowing_total_is_not_for_sale(): void
    {
        $plan = $this->dataBlockPlan(rules: [50 => [0, 9000]]);
        $this->basePrice($plan, '40.00');
        foreach (['-1.00', '1.234', 'abc', '1e3'] as $bad) {
            $this->assertRefused(str_starts_with($bad, '-') ? 'price_sell_negative' : 'price_sell_invalid', fn () => $this->blockPrice($plan, 50, $bad));
        }
        $this->assertRefused('block_price_size_unknown', fn () => $this->blockPrice($plan, 500, '10.00'));

        $this->blockPrice($plan, 50, '9999999999999999.99');
        $huge = $this->publishedConfiguration($plan, [50 => 9000]);
        $this->assertRefused('configuration_price_overflow', fn () => $this->quoter()->price($huge, 'USD'));
        $this->assertSame([], $this->newActivationOffers());
    }

    public function test_plan_kind_and_block_fields_are_validated(): void
    {
        $catalog = app(PlanCatalogService::class);
        $manager = $this->planManager();

        $this->assertRefused('plan_pricing_method_invalid', fn () => $catalog->createPlan($manager, ['key' => 'p1', 'name_ar' => 'x', 'configuration_kind' => 'data_blocks']));
        $this->assertRefused('plan_data_blocks_allowance_invalid', fn () => $catalog->createPlan($manager, ['key' => 'p2', 'name_ar' => 'x', 'configuration_kind' => 'data_blocks', 'pricing_method' => 'component', 'data_allowance_gb' => 100]));
        $this->assertRefused('plan_data_blocks_allowance_invalid', fn () => $catalog->createPlan($manager, ['key' => 'p3', 'name_ar' => 'x', 'configuration_kind' => 'data_blocks', 'pricing_method' => 'component', 'is_unlimited' => true]));
        $this->assertRefused('plan_block_fields_not_applicable', fn () => $catalog->createPlan($manager, ['key' => 'p4', 'name_ar' => 'x', 'pricing_method' => 'component']));
        $this->assertRefused('plan_configuration_kind_invalid', fn () => $catalog->createPlan($manager, ['key' => 'p5', 'name_ar' => 'x', 'configuration_kind' => 'bundle']));

        $fixed = $catalog->createPlan($manager, ['key' => 'fixed-one', 'name_ar' => 'ثابتة']);
        $this->assertSame(CommercialPlan::KIND_FIXED, $fixed->fresh()->configuration_kind);
        $this->assertRefused('plan_configuration_kind_immutable', fn () => $catalog->updatePlan($manager, $fixed, ['configuration_kind' => 'data_blocks']));
        $this->assertRefused('configuration_plan_not_configurable', fn () => app(PlanConfigurationService::class)->createConfiguration($manager, $fixed, [50 => 1]));

        $blocks = $this->dataBlockPlan();
        $catalog->updatePlan($manager, $blocks, ['pricing_method' => CommercialPlan::PRICING_FIXED, 'min_total_blocks' => 2]);
        $this->assertSame([CommercialPlan::PRICING_FIXED, 2], [$blocks->fresh()->pricing_method, $blocks->fresh()->min_total_blocks]);
        $this->assertRefused('plan_min_total_blocks_invalid', fn () => $catalog->updatePlan($manager, $blocks, ['min_total_blocks' => -1]));
    }

    public function test_a_block_rule_links_only_a_classified_data_block_sku_and_a_used_size_stays(): void
    {
        $plan = $this->dataBlockPlan(productId: 'cy-consumer-local-priority-terminal-access-fee');
        $service = app(PlanConfigurationService::class);
        $subscription = $this->classifiedProduct('cy-some-subscription');
        $unclassified = ProviderProduct::create(['product_id' => 'cy-raw-block', 'region_code' => 'CY', 'product_type' => ProviderProduct::TYPE_DATA_BLOCK, 'is_unlimited' => false]);
        // Until 2026-10-31 any classified block attached here. A block must
        // now show its Priority family (DataBlockProductFamily), and only an
        // id a real read showed can: a classified one nobody read is refused.
        $classifiedOnly = $this->classifiedProduct('cy-block-50', ProviderProduct::TYPE_DATA_BLOCK);
        $block = $this->classifiedProduct('cy-consumer-local-priority-50gb-data-block', ProviderProduct::TYPE_DATA_BLOCK);

        $this->assertRefused('block_product_not_data_block', fn () => $service->setBlockRule($this->planManager(), $plan, ['block_size_gb' => 50, 'max_quantity' => 9, 'provider_product_id' => $subscription->id]));
        $this->assertRefused('block_product_not_data_block', fn () => $service->setBlockRule($this->planManager(), $plan, ['block_size_gb' => 50, 'max_quantity' => 9, 'provider_product_id' => $unclassified->id]));
        $this->assertRefused('block_product_family_unknown', fn () => $service->setBlockRule($this->planManager(), $plan, ['block_size_gb' => 50, 'max_quantity' => 9, 'provider_product_id' => $classifiedOnly->id]));
        $rule = $service->setBlockRule($this->planManager(), $plan, ['block_size_gb' => 50, 'max_quantity' => 9, 'provider_product_id' => $block->id]);
        $this->assertSame($block->id, $rule->provider_product_id);
        $this->assertRefused('block_quantity_limits_invalid', fn () => $service->setBlockRule($this->planManager(), $plan, ['block_size_gb' => 50, 'min_quantity' => 5, 'max_quantity' => 4]));

        $this->publishedConfiguration($plan, [50 => 1]);
        $this->assertRefused('block_rule_in_use', fn () => $service->removeBlockRule($this->planManager(), $rule));
        $unused = CommercialPlanBlockRule::query()->where('block_size_gb', 500)->firstOrFail();
        $service->removeBlockRule($this->planManager(), $unused);
        $this->assertFalse(CommercialPlanBlockRule::query()->whereKey($unused->id)->exists());
    }

    public function test_every_configuration_mutator_refuses_a_non_holder_and_audits_the_denial_by_its_success_name(): void
    {
        $plan = $this->componentPlan();
        $configuration = $this->publishedConfiguration($plan, [50 => 1]);
        $rule = CommercialPlanBlockRule::query()->where('block_size_gb', 50)->firstOrFail();
        $stranger = User::factory()->create();
        $configurations = app(PlanConfigurationService::class);
        $prices = app(ConfigurationPriceService::class);

        $attempts = [
            'plan.block_rule_set' => fn () => $configurations->setBlockRule($stranger, $plan, ['block_size_gb' => 50, 'max_quantity' => 1]),
            'plan.block_rule_removed' => fn () => $configurations->removeBlockRule($stranger, $rule),
            'plan.configuration_created' => fn () => $configurations->createConfiguration($stranger, $plan, [50 => 3]),
            'plan.configuration_updated' => fn () => $configurations->updateConfiguration($stranger, $configuration, ['published_new_activation' => false]),
            'plan.block_price_versioned' => fn () => $prices->addBlockPriceVersion($stranger, $plan, ['block_size_gb' => 50, 'currency' => 'USD', 'unit_sell_price' => '1.00']),
            'plan.configuration_price_versioned' => fn () => $prices->addConfigurationPriceVersion($stranger, $configuration, ['currency' => 'USD', 'sell_price' => '1.00']),
        ];
        foreach ($attempts as $action => $attempt) {
            $this->assertRefused('plan_forbidden', $attempt);
            $this->assertTrue(
                AuditEvent::query()->where('action', $action)->where('result', 'denied')->where('actor_user_id', $stranger->id)->exists(),
                "no denied audit row for {$action}",
            );
        }
        // Nothing moved.
        $this->assertSame(9, $rule->fresh()->max_quantity);
        $this->assertTrue($configuration->fresh()->published_new_activation);
        $this->assertSame(1, CommercialPlanConfiguration::query()->count());
        $this->assertSame(2, CommercialBlockPrice::query()->count());
        $this->assertSame(0, CommercialConfigurationPrice::query()->count());

        // Control: the holder's writes are audited as successes.
        $this->assertTrue(AuditEvent::query()->where('action', 'plan.configuration_created')->where('result', 'success')->exists());
        $this->assertTrue(AuditEvent::query()->where('action', 'plan.block_price_versioned')->where('result', 'success')->exists());
    }

    // New boundary (manual commercial workflow, 2026-11-01): a published, priced
    // plan-change configuration is OFFERED and filable with the master
    // dynamic-catalog flag alone — the `configurable_plan_change_enabled`
    // AUTOMATION sub-gate is no longer required to offer or file it (an operator
    // changes it by hand). The automated WRITE stays refused at the claim, since
    // `dataBlockWritesEnabled` still ANDs that flag. Replaces the old test that
    // asserted the offer was gated off without the automation flag.
    public function test_plan_change_offers_a_configuration_without_the_automation_flag_while_the_write_stays_gated(): void
    {
        $plan = $this->componentPlan();
        $this->publishedConfiguration($plan, [50 => 1], newActivation: false, planChange: true);

        // dynamic_plans_enabled is on (setUp); the automation flag is off.
        config(['accounts.configurable_plan_change_enabled' => false]);
        $this->assertCount(1, $this->catalog()->configurationOffersAnyRegion(CommercialPlan::DIRECTION_PLAN_CHANGE, 'USD'));

        // Control: the automated write is still refused — the automation flag,
        // ANDed into dataBlockWritesEnabled, stays off.
        $this->assertFalse(DynamicPlans::dataBlockWritesEnabled());

        // The master catalog flag still governs: with it off, nothing is offered.
        config(['accounts.dynamic_plans_enabled' => false]);
        $this->assertSame([], $this->catalog()->configurationOffersAnyRegion(CommercialPlan::DIRECTION_PLAN_CHANGE, 'USD'));
    }

    public function test_the_quotes_migration_never_drops_a_frozen_price_on_rollback(): void
    {
        $this->frozenActivationSelection();
        $migration = require base_path('app/Modules/Accounts/Database/migrations/2026_10_30_000006_create_commercial_price_quotes.php');
        // Its own quote guard, reached even if the plan were somehow gone.
        CommercialPlan::query()->update(['configuration_kind' => 'fixed']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Commercial price quotes exist');
        $migration->down();
    }

    /**
     * Rollback runs this change's migrations newest first. The first of them
     * must refuse while any data-block plan exists — before it drops an
     * attempt's quote link — or a later refusal leaves a half-rolled-back
     * schema (MySQL DDL does not roll back) and older code selling a plan's
     * base price as the whole product.
     */
    public function test_a_rollback_with_a_data_block_plan_stops_before_dropping_anything(): void
    {
        $this->dataBlockPlan();
        $files = [
            'app/Modules/StarlinkIntake/Database/migrations/2026_10_30_000007_add_commercial_price_quote_to_activation_jobs.php',
            'app/Modules/Accounts/Database/migrations/2026_10_30_000006_create_commercial_price_quotes.php',
            'app/Modules/Accounts/Database/migrations/2026_10_30_000005_create_commercial_configuration_prices.php',
            'app/Modules/Accounts/Database/migrations/2026_10_30_000004_create_commercial_block_prices.php',
            'app/Modules/Accounts/Database/migrations/2026_10_30_000003_create_commercial_plan_configurations.php',
            'app/Modules/Accounts/Database/migrations/2026_10_30_000002_create_commercial_plan_block_rules.php',
            'app/Modules/Accounts/Database/migrations/2026_10_30_000001_add_data_block_configuration_to_commercial_plans.php',
        ];
        foreach ($files as $file) {
            try {
                (require base_path($file))->down();
                $this->fail("{$file} rolled back over a data-block plan");
            } catch (RuntimeException $refused) {
                $this->assertSame('Data-block plans exist; retain this additive schema during rollback.', $refused->getMessage());
            }
        }
        $this->assertTrue(Schema::hasColumn('intake_activation_jobs', 'commercial_price_quote_id'));
        $this->assertTrue(Schema::hasTable('commercial_plan_block_rules'));
        $this->assertTrue(Schema::hasColumn('commercial_plans', 'configuration_kind'));
    }

    public function test_the_data_block_migrations_round_trip_without_quotes(): void
    {
        $quotes = require base_path('app/Modules/Accounts/Database/migrations/2026_10_30_000006_create_commercial_price_quotes.php');
        $jobs = require base_path('app/Modules/StarlinkIntake/Database/migrations/2026_10_30_000007_add_commercial_price_quote_to_activation_jobs.php');

        $jobs->down();
        $quotes->down();
        $this->assertFalse(Schema::hasTable('commercial_price_quotes'));
        $this->assertFalse(Schema::hasColumn('starlink_accounts', 'commercial_price_quote_id'));
        $quotes->up();
        $jobs->up();
        $this->assertTrue(Schema::hasColumn('intake_activation_jobs', 'commercial_price_quote_id'));
        $this->assertTrue(Schema::hasColumn('provider_billing_invoice_batch_items', 'commercial_price_quote_id'));

        // The activation table still enforces its active-slot rule after the
        // column change: SQLite rebuilds the table and drops manual triggers
        // (the migration restores them); MySQL keeps its CHECK in place.
        $submission = IntakeSubmission::create([
            'reference' => 'REQRT001', 'command' => 'new_activation', 'identifier_type' => 'serial',
            'identifier_value' => '4PBA05918999', 'status' => IntakeSubmission::STATUS_PENDING,
            'approval_status' => IntakeSubmission::APPROVAL_APPROVED, 'sender_telegram_id' => '500', 'priority' => 'normal',
        ]);
        $this->expectException(QueryException::class);
        $this->expectExceptionMessage(DB::getDriverName() === 'sqlite' ? 'invalid activation active_slot' : 'intake_activation_jobs_active_slot_chk');
        DB::table('intake_activation_jobs')->insert([
            'submission_id' => $submission->id, 'attempt_number' => 1, 'status' => 'pending', 'active_slot' => null,
            'classification_name_snapshot' => 'شركة', 'device_type' => 'standard', 'package' => '100gb',
            'identifier_type' => 'serial', 'identifier_value' => '4PBA05918999', 'customer_name' => 'Ahmad Ali',
            'entity' => 'فرع', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function assertRefused(string $code, \Closure $attempt): void
    {
        try {
            $attempt();
            $this->fail("expected refusal {$code}");
        } catch (PlanCatalogException $refused) {
            $this->assertSame($code, $refused->getMessage());
        }
    }

    private function assertRuntime(string $message, \Closure $attempt): void
    {
        try {
            $attempt();
            $this->fail("expected {$message}");
        } catch (RuntimeException $e) {
            $this->assertSame($message, $e->getMessage());
        }
    }
}
