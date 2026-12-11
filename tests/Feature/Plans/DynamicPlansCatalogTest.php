<?php

declare(strict_types=1);

namespace Tests\Feature\Plans;

use App\Models\User;
use App\Modules\Accounts\Models\CommercialPlan;
use App\Modules\Accounts\Models\ProviderProduct;
use App\Modules\Accounts\Services\Plans\CatalogIntegrityValidator;
use App\Modules\Accounts\Services\Plans\CommercialCatalogQuery;
use App\Modules\Accounts\Services\Plans\CustomerPlanSelection;
use App\Modules\Accounts\Services\Plans\PlanCatalogException;
use App\Modules\Accounts\Services\Plans\PlanCatalogService;
use App\Modules\Accounts\Services\Plans\PlanPricingService;
use App\Modules\Accounts\Services\Plans\PlanProviderMappingService;
use App\Modules\Accounts\ValueObjects\MinorUnits;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Console\GrantExplicitPermissionCommand;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use RuntimeException;
use Tests\TestCase;

final class DynamicPlansCatalogTest extends TestCase
{
    use RefreshDatabase;

    private function manager(): User
    {
        $user = User::factory()->create();
        app(PlatformPermissionService::class)->bootstrapGrant(
            $user->fresh(),
            PlatformPermissionService::PLANS_MANAGE,
            new GrantExplicitPermissionCommand,
        );

        return $user->fresh();
    }

    private function catalog(): PlanCatalogService
    {
        return app(PlanCatalogService::class);
    }

    private function pricing(): PlanPricingService
    {
        return app(PlanPricingService::class);
    }

    private function mapping(): PlanProviderMappingService
    {
        return app(PlanProviderMappingService::class);
    }

    private function product(string $id, string $region): ProviderProduct
    {
        $reviewer = User::factory()->create();

        $product = ProviderProduct::create([
            'product_id' => $id, 'region_code' => $region, 'currency' => 'EUR',
            'product_type' => ProviderProduct::TYPE_SUBSCRIPTION_PLAN, 'is_unlimited' => false,
            'data_allowance_gb' => 100,
        ]);
        $product->forceFill(['classified_by_user_id' => $reviewer->id, 'classified_at' => now()])->save();

        return $product->fresh();
    }

    // 1 + 8 — CRUD, state transitions, independent visibility flags.
    public function test_a_plan_moves_through_its_lifecycle_and_archival_blocks_edits(): void
    {
        $actor = $this->manager();
        $plan = $this->catalog()->createPlan($actor, [
            'key' => 'roam-200', 'name_ar' => 'تجوال 200', 'data_allowance_gb' => 200,
            'visible_in_plan_change' => true, 'visible_in_new_activation' => false,
        ]);
        $this->assertSame(CommercialPlan::STATUS_DRAFT, $plan->status);
        $this->assertTrue($plan->visible_in_plan_change);
        $this->assertFalse($plan->visible_in_new_activation);
        $this->assertDatabaseHas('audit_events', ['module' => 'accounts', 'action' => 'plan.created', 'result' => 'success']);

        $this->assertSame(CommercialPlan::STATUS_ACTIVE, $this->catalog()->activate($actor, $plan)->status);
        $this->assertSame(CommercialPlan::STATUS_DISABLED, $this->catalog()->disable($actor, $plan)->status);
        $archived = $this->catalog()->archive($actor, $plan);
        $this->assertSame(CommercialPlan::STATUS_ARCHIVED, $archived->status);
        $this->assertNotNull($archived->archived_at);

        $this->expectException(PlanCatalogException::class);
        $this->expectExceptionMessage('plan_archived');
        $this->catalog()->updatePlan($actor, $archived, ['name_ar' => 'x']);
    }

    // 2 — unique plan identifiers.
    public function test_duplicate_plan_key_is_refused(): void
    {
        $actor = $this->manager();
        $this->catalog()->createPlan($actor, ['key' => 'dup', 'name_ar' => 'أ']);
        $this->expectException(PlanCatalogException::class);
        $this->expectExceptionMessage('plan_key_taken');
        $this->catalog()->createPlan($actor, ['key' => 'dup', 'name_ar' => 'ب']);
    }

    // 3 — provider product identity + regional separation.
    public function test_same_sku_in_two_regions_are_distinct_products(): void
    {
        $cy = $this->product('roam-x-0526', 'CY');
        $gr = $this->product('roam-x-0526', 'GR');
        $this->assertNotSame($cy->id, $gr->id);
        $this->assertDatabaseCount('provider_products', 2);
    }

    // 4 — mapping ambiguity prevention (provider product -> one plan per direction).
    public function test_a_provider_product_cannot_map_to_two_plans_for_overlapping_directions(): void
    {
        $actor = $this->manager();
        $a = $this->catalog()->createPlan($actor, ['key' => 'plan-a', 'name_ar' => 'أ']);
        $b = $this->catalog()->createPlan($actor, ['key' => 'plan-b', 'name_ar' => 'ب']);
        $product = $this->product('roam-100-0526', 'CY');

        $this->mapping()->addMapping($actor, $a, $product, ['direction' => 'both']);
        // 'both' overlaps 'plan_change', and it is a DIFFERENT plan.
        $this->expectException(PlanCatalogException::class);
        $this->expectExceptionMessage('mapping_ambiguous');
        $this->mapping()->addMapping($actor, $b, $product, ['direction' => 'plan_change']);
    }

    public function test_one_plan_may_map_to_several_skus(): void
    {
        $actor = $this->manager();
        $plan = $this->catalog()->createPlan($actor, ['key' => 'plan-100', 'name_ar' => '100']);
        $old = $this->product('roam-100', 'CY');
        $new = $this->product('roam-100-0526', 'CY');
        $this->mapping()->addMapping($actor, $plan, $old);
        $this->mapping()->addMapping($actor, $plan, $new);
        $this->assertSame(2, $plan->providerMappings()->count());
    }

    // 5 — selling price vs provider cost are separate.
    public function test_sell_price_and_cost_are_stored_separately(): void
    {
        $actor = $this->manager();
        $plan = $this->catalog()->createPlan($actor, ['key' => 'p', 'name_ar' => 'p']);
        $price = $this->pricing()->addPriceVersion($actor, $plan, [
            'currency' => 'EUR', 'sell_price' => '45.00', 'cost' => '37.82',
        ]);
        $this->assertSame(4500, $price->sell_price_minor);
        $this->assertSame(3782, $price->cost_minor);
        $this->assertSame('45.00', $price->sellPriceDecimal());
    }

    // 6 — multiple currencies + minor-unit handling.
    public function test_minor_units_are_currency_aware(): void
    {
        $this->assertSame(2, MinorUnits::exponentFor('EUR'));
        $this->assertSame(0, MinorUnits::exponentFor('JPY'));
        $this->assertSame(3, MinorUnits::exponentFor('KWD'));
        $this->assertSame(4500, MinorUnits::toMinor('45', 2));
        $this->assertSame(7983, MinorUnits::toMinor('79.83', 2));
        $this->assertSame(1200, MinorUnits::toMinor('1200', 0));
        $this->assertSame(79830, MinorUnits::toMinor('79.830', 3));
        $this->assertSame('1200', MinorUnits::toDecimal(1200, 0));
        $this->assertSame('79.830', MinorUnits::toDecimal(79830, 3));

        $actor = $this->manager();
        $plan = $this->catalog()->createPlan($actor, ['key' => 'jp', 'name_ar' => 'jp']);
        $jpy = $this->pricing()->addPriceVersion($actor, $plan, ['currency' => 'JPY', 'sell_price' => '1200']);
        $this->assertSame(0, $jpy->minor_unit_exponent);
        $this->assertSame(1200, $jpy->sell_price_minor);
        // More fractional digits than the currency allows is refused.
        $this->expectException(PlanCatalogException::class);
        $this->expectExceptionMessage('price_sell_invalid');
        $this->pricing()->addPriceVersion($actor, $plan, ['currency' => 'JPY', 'sell_price' => '12.5']);
    }

    // 7 — price-version immutability + effective-date boundaries.
    public function test_price_revision_creates_a_new_version_and_history_is_immutable(): void
    {
        $actor = $this->manager();
        $plan = $this->catalog()->createPlan($actor, ['key' => 'p', 'name_ar' => 'p']);
        $t0 = Carbon::create(2026, 1, 1, 0, 0, 0, 'UTC');
        $t1 = Carbon::create(2026, 6, 1, 0, 0, 0, 'UTC');

        $v1 = $this->pricing()->addPriceVersion($actor, $plan, ['currency' => 'EUR', 'sell_price' => '45.00', 'effective_from' => $t0]);
        $v2 = $this->pricing()->addPriceVersion($actor, $plan, ['currency' => 'EUR', 'sell_price' => '50.00', 'effective_from' => $t1]);

        $v1->refresh();
        $this->assertNotNull($v1->effective_to, 'the superseded version was not closed');
        $this->assertTrue($v1->effective_to->equalTo($t1));
        $this->assertTrue($v2->isOpen());
        // Exactly one open version per (plan, currency).
        $this->assertSame(1, $plan->prices()->whereNull('effective_to')->where('currency', 'EUR')->count());

        // currentPrice resolves by date.
        $this->assertSame($v1->id, $this->pricing()->currentPrice($plan, 'EUR', Carbon::create(2026, 3, 1, 0, 0, 0, 'UTC'))->id);
        $this->assertSame($v2->id, $this->pricing()->currentPrice($plan, 'EUR', Carbon::create(2026, 7, 1, 0, 0, 0, 'UTC'))->id);

        // A historical figure can never be rewritten.
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('commercial_plan_price_immutable');
        $v1->sell_price_minor = 1;
        $v1->save();
    }

    public function test_a_backdated_price_version_is_refused(): void
    {
        $actor = $this->manager();
        $plan = $this->catalog()->createPlan($actor, ['key' => 'p', 'name_ar' => 'p']);
        $t1 = Carbon::create(2026, 6, 1, 0, 0, 0, 'UTC');
        $this->pricing()->addPriceVersion($actor, $plan, ['currency' => 'EUR', 'sell_price' => '45.00', 'effective_from' => $t1]);
        $this->expectException(PlanCatalogException::class);
        $this->expectExceptionMessage('price_overlap');
        $this->pricing()->addPriceVersion($actor, $plan, ['currency' => 'EUR', 'sell_price' => '50.00', 'effective_from' => Carbon::create(2026, 1, 1, 0, 0, 0, 'UTC')]);
    }

    // 8 — catalog query respects status + independent visibility flags.
    public function test_catalog_query_offers_only_active_and_visible_plans_per_direction(): void
    {
        $actor = $this->manager();
        $pc = $this->catalog()->createPlan($actor, ['key' => 'pc-only', 'name_ar' => 'تغيير', 'visible_in_plan_change' => true, 'sort_order' => 1]);
        $na = $this->catalog()->createPlan($actor, ['key' => 'na-only', 'name_ar' => 'تفعيل', 'visible_in_new_activation' => true, 'sort_order' => 2]);
        $draft = $this->catalog()->createPlan($actor, ['key' => 'draft', 'name_ar' => 'مسودة', 'visible_in_plan_change' => true]);
        $this->catalog()->activate($actor, $pc);
        $this->catalog()->activate($actor, $na);
        // $draft stays draft.

        $query = app(CommercialCatalogQuery::class);
        $changeKeys = $query->plansForDirection(CommercialPlan::DIRECTION_PLAN_CHANGE)->pluck('key')->all();
        $this->assertSame(['pc-only'], $changeKeys, 'draft/other-direction plans leaked into plan-change');
        $this->assertSame(['na-only'], $query->plansForDirection(CommercialPlan::DIRECTION_NEW_ACTIVATION)->pluck('key')->all());
    }

    public function test_consumer_offer_projects_selling_price_without_internal_or_provider_financials(): void
    {
        $actor = $this->manager();
        $plan = $this->catalog()->createPlan($actor, [
            'key' => 'usd-100', 'name_ar' => 'باقة 100 GB', 'data_allowance_gb' => 100,
            'visible_in_plan_change' => true,
        ]);
        $this->catalog()->activate($actor, $plan);
        $price = $this->pricing()->addPriceVersion($actor, $plan, [
            'currency' => 'USD', 'sell_price' => '65.00', 'cost' => '45.00',
            'tax_rate_bp' => 1000, 'tax' => '6.50', 'fees' => ['setup_minor' => 250],
        ]);
        $product = $this->product('us-100-0526', 'US');
        $product->forceFill(['reference_price_minor' => 4800, 'reference_price_tax_excl_minor' => 4400])->save();
        $this->mapping()->addMapping($actor, $plan, $product, ['direction' => 'plan_change']);

        $offers = app(CommercialCatalogQuery::class)->offer('plan_change', 'USD', 'US');

        $this->assertCount(1, $offers);
        $offer = $offers[0];
        $this->assertSame([
            'id', 'key', 'name_ar', 'description', 'data_allowance_gb', 'is_unlimited',
        ], array_keys($offer['plan']));
        $this->assertSame([
            'id', 'currency', 'minor_unit_exponent', 'sell_price_minor', 'billing_cycle', 'effective_from',
        ], array_keys($offer['price']));
        $this->assertSame($price->id, $offer['price']['id']);
        $this->assertSame(6500, $offer['price']['sell_price_minor']);
        $this->assertSame('USD', $offer['price']['currency']);
        $this->assertArrayNotHasKey('cost_minor', $offer['price']);
        $this->assertArrayNotHasKey('tax_minor', $offer['price']);
        $this->assertArrayNotHasKey('tax_rate_bp', $offer['price']);
        $this->assertArrayNotHasKey('fees', $offer['price']);
        $this->assertSame(['id', 'region_code', 'direction'], array_keys($offer['mapping']));
        $this->assertArrayNotHasKey('account_constraint', $offer['mapping']);
        $this->assertArrayNotHasKey('reference_price_minor', $offer);
        $this->assertArrayNotHasKey('reference_price_tax_excl_minor', $offer);
    }

    public function test_request_time_choices_deduplicate_regions_and_freeze_only_the_customer_price(): void
    {
        $actor = $this->manager();
        $plan = $this->catalog()->createPlan($actor, [
            'key' => 'region-plan', 'name_ar' => 'باقة المناطق', 'visible_in_new_activation' => true,
        ]);
        $this->catalog()->activate($actor, $plan);
        $price = $this->pricing()->addPriceVersion($actor, $plan, [
            'currency' => 'USD', 'sell_price' => '115.00', 'cost' => '74.00',
        ]);
        $this->mapping()->addMapping($actor, $plan, $this->product('us-region-plan', 'US'), ['direction' => 'new_activation']);
        $this->mapping()->addMapping($actor, $plan, $this->product('cy-region-plan', 'CY'), ['direction' => 'new_activation']);

        $offers = app(CommercialCatalogQuery::class)->customerOffersAnyRegion('new_activation', 'USD');
        $this->assertCount(1, $offers);
        $this->assertSame(11500, $offers[0]['price']['sell_price_minor']);
        $this->assertArrayNotHasKey('mapping', $offers[0]);
        $this->assertArrayNotHasKey('cost_minor', $offers[0]['price']);

        $snapshot = app(CustomerPlanSelection::class)->snapshot($plan->id, $price->id, 'new_activation', 'USD');
        $this->assertSame([
            'plan_id', 'plan_key', 'plan_name_ar', 'price_id', 'currency', 'minor_unit_exponent',
            'sell_price_minor', 'billing_cycle', 'selected_at',
        ], array_keys($snapshot));
        $this->assertSame(11500, $snapshot['sell_price_minor']);
        $this->assertNull(app(CustomerPlanSelection::class)->snapshot($plan->id, $price->id + 1, 'new_activation', 'USD'));
    }

    // Both manual workflows apply the request's frozen selection, not a SKU:
    // plan change on «تم التغيير», new activation on Billing's success. This
    // replaces the old activation-only mapping gate (owner, 2026-11-07); the
    // provider-facing offer and automated execution still require a mapping.
    public function test_fixed_plans_are_offered_and_filable_for_both_manual_workflows_without_a_provider_mapping(): void
    {
        $actor = $this->manager();
        $plan = $this->catalog()->createPlan($actor, [
            'key' => 'unmapped-100', 'name_ar' => 'باقة بلا ربط', 'data_allowance_gb' => 100,
            'visible_in_plan_change' => true, 'visible_in_new_activation' => true,
        ]);
        $this->catalog()->activate($actor, $plan);
        $price = $this->pricing()->addPriceVersion($actor, $plan, [
            'currency' => 'USD', 'sell_price' => '65.00', 'cost' => '45.00',
            'tax_rate_bp' => 1000, 'tax' => '6.50', 'fees' => ['setup_minor' => 250],
        ]);
        $catalog = app(CommercialCatalogQuery::class);

        // Plan change: offered despite no Starlink mapping, and the filing's own
        // validation (`CustomerPlanSelection::snapshot`) accepts it too.
        $planChange = $catalog->customerOffersAnyRegion('plan_change', 'USD');
        $this->assertSame([$plan->id], array_map(fn ($o) => $o['plan']['id'], $planChange));
        $this->assertArrayHasKey('timing_options', $planChange[0]);
        $this->assertNotNull(app(CustomerPlanSelection::class)->snapshot($plan->id, $price->id, 'plan_change', 'USD', null, 'immediate'));

        $activation = $catalog->customerOffersAnyRegion('new_activation', 'USD');
        $this->assertSame([$plan->id], array_column(array_column($activation, 'plan'), 'id'));
        $selection = app(CustomerPlanSelection::class)->snapshot($plan->id, $price->id, 'new_activation', 'USD');
        $this->assertNotNull($selection);
        $this->assertSame(6500, $selection['sell_price_minor']);
        $this->assertArrayNotHasKey('cost_minor', $selection);
        $this->assertSame([], $catalog->offer('new_activation', 'USD', 'US'), 'request visibility must not invent provider eligibility');
        $this->assertNull($catalog->providerMappingFor($plan, 'new_activation', 'US'));

        // A real mapping still serves the provider-facing query, while the
        // request choice remains one plan regardless of mapping availability.
        $this->mapping()->addMapping($actor, $plan, $this->product('us-unmapped-100', 'US'), ['direction' => 'new_activation']);
        $this->assertSame([$plan->id], array_map(fn ($o) => $o['plan']['id'], $catalog->customerOffersAnyRegion('new_activation', 'USD')));
        $this->assertCount(1, $catalog->offer('new_activation', 'USD', 'US'));
    }

    public function test_unmapped_fixed_activation_still_requires_publication_and_a_current_price_in_the_requested_currency(): void
    {
        $actor = $this->manager();
        $plan = $this->catalog()->createPlan($actor, [
            'key' => 'manual-activation', 'name_ar' => 'باقة يدوية', 'visible_in_new_activation' => true,
        ]);
        $this->catalog()->activate($actor, $plan);
        $catalog = app(CommercialCatalogQuery::class);
        $selection = app(CustomerPlanSelection::class);
        $this->assertSame([], $catalog->customerOffersAnyRegion('new_activation', 'USD'));
        $price = $this->pricing()->addPriceVersion($actor, $plan, ['currency' => 'USD', 'sell_price' => '115.00']);
        $this->assertNotNull($selection->snapshot($plan->id, $price->id, 'new_activation', 'USD'));
        $this->assertNull($selection->snapshot($plan->id, $price->id, 'new_activation', 'EUR'));

        foreach ([
            ['visible_in_new_activation' => false],
            ['status' => CommercialPlan::STATUS_DRAFT],
            ['status' => CommercialPlan::STATUS_DISABLED],
            ['status' => CommercialPlan::STATUS_ARCHIVED],
        ] as $unavailable) {
            $plan->forceFill($unavailable)->save();
            $this->assertSame([], $catalog->customerOffersAnyRegion('new_activation', 'USD'));
            $this->assertNull($selection->snapshot($plan->id, $price->id, 'new_activation', 'USD'));
            $plan->forceFill(['visible_in_new_activation' => true, 'status' => CommercialPlan::STATUS_ACTIVE])->save();
        }

        // Price expiry is still enforced even when provider resolution is not.
        $price->forceFill(['effective_to' => now()])->save();
        $this->assertSame([], $catalog->customerOffersAnyRegion('new_activation', 'USD'));
        $this->assertNull($selection->snapshot($plan->id, $price->id, 'new_activation', 'USD'));
    }

    public function test_new_activation_visibility_can_hide_and_restore_multiple_plans_without_changing_plan_change(): void
    {
        $actor = $this->manager();
        $first = $this->catalog()->createPlan($actor, [
            'key' => 'visibility-first', 'name_ar' => 'الأولى',
            'visible_in_new_activation' => true, 'visible_in_plan_change' => true,
        ]);
        $second = $this->catalog()->createPlan($actor, [
            'key' => 'visibility-second', 'name_ar' => 'الثانية',
            'visible_in_new_activation' => true, 'visible_in_plan_change' => true,
        ]);
        $this->catalog()->activate($actor, $first);
        $this->catalog()->activate($actor, $second);
        $query = app(CommercialCatalogQuery::class);

        $this->assertEqualsCanonicalizing([$first->id, $second->id], $query->plansForDirection('new_activation')->modelKeys());
        $this->catalog()->updatePlan($actor, $first->fresh(), ['visible_in_new_activation' => false]);
        $this->catalog()->updatePlan($actor, $second->fresh(), ['visible_in_new_activation' => false]);
        $this->assertSame([], $query->plansForDirection('new_activation')->modelKeys());
        $this->assertEqualsCanonicalizing([$first->id, $second->id], $query->plansForDirection('plan_change')->modelKeys());

        $this->catalog()->updatePlan($actor, $second->fresh(), ['visible_in_new_activation' => true]);
        $this->assertSame([$second->id], $query->plansForDirection('new_activation')->modelKeys());
        $this->catalog()->updatePlan($actor, $first->fresh(), ['visible_in_new_activation' => true]);
        $this->assertEqualsCanonicalizing([$first->id, $second->id], $query->plansForDirection('new_activation')->modelKeys());
        $this->assertSame(CommercialPlan::STATUS_ACTIVE, $first->fresh()->status);
        $this->assertSame(CommercialPlan::STATUS_ACTIVE, $second->fresh()->status);
    }

    public function test_integrity_names_each_missing_prerequisite_for_an_offer(): void
    {
        $actor = $this->manager();
        $plan = $this->catalog()->createPlan($actor, ['key' => 'p', 'name_ar' => 'p', 'visible_in_plan_change' => true]);
        $this->catalog()->activate($actor, $plan);
        $validator = app(CatalogIntegrityValidator::class);

        $result = $validator->publishability($plan, 'plan_change', 'EUR', 'CY');
        $this->assertFalse($result['ok']);
        $this->assertContains('no_current_price_in_currency', $result['reasons']);
        $this->assertContains('no_provider_mapping', $result['reasons']);

        $this->pricing()->addPriceVersion($actor, $plan, ['currency' => 'EUR', 'sell_price' => '45.00']);
        $this->mapping()->addMapping($actor, $plan, $this->product('roam-100-0526', 'CY'), ['direction' => 'plan_change']);
        $this->assertTrue($validator->publishability($plan, 'plan_change', 'EUR', 'CY')['ok']);
    }

    // 9 — archived plan keeps its historical price/mapping references.
    public function test_archived_plan_keeps_its_price_and_mapping_rows(): void
    {
        $actor = $this->manager();
        $plan = $this->catalog()->createPlan($actor, ['key' => 'p', 'name_ar' => 'p']);
        $this->pricing()->addPriceVersion($actor, $plan, ['currency' => 'EUR', 'sell_price' => '45.00']);
        $this->mapping()->addMapping($actor, $plan, $this->product('roam-100-0526', 'CY'));
        $this->catalog()->archive($actor, $plan);

        $this->assertDatabaseHas('commercial_plan_prices', ['commercial_plan_id' => $plan->id]);
        $this->assertDatabaseHas('commercial_plan_provider_map', ['commercial_plan_id' => $plan->id]);
        $this->assertSame('45.00', $plan->prices()->first()->sellPriceDecimal());
    }

    // 13 — authorization of administrative domain operations.
    public function test_a_user_without_the_permission_cannot_manage_the_catalog(): void
    {
        $outsider = User::factory()->create();
        try {
            $this->catalog()->createPlan($outsider, ['key' => 'p', 'name_ar' => 'p']);
            $this->fail('an unauthorised user created a plan');
        } catch (PlanCatalogException $e) {
            $this->assertSame('plan_forbidden', $e->getMessage());
        }
        $this->assertDatabaseCount('commercial_plans', 0);
        $this->assertDatabaseHas('audit_events', ['module' => 'accounts', 'action' => 'plan.created', 'result' => 'denied']);
    }

    // Every mutator is gated — not just createPlan. A non-holder is refused by
    // each of the nine write entry points, nothing changes, and a `denied` row is
    // written. (Guards against one authorize() call being dropped unnoticed.)
    public function test_every_catalog_mutator_refuses_a_non_holder_and_audits_the_denial(): void
    {
        $manager = $this->manager();
        $outsider = User::factory()->create();

        // Set up real entities as the manager, so the outsider's calls fail on
        // permission, not on a missing row.
        $plan = $this->catalog()->createPlan($manager, ['key' => 'p', 'name_ar' => 'p']);
        $product = $this->product('roam-100-0526', 'CY');
        $this->pricing()->addPriceVersion($manager, $plan, ['currency' => 'EUR', 'sell_price' => '45.00']);
        $mapping = $this->mapping()->addMapping($manager, $plan, $product, ['direction' => 'plan_change']);

        $attempts = [
            'plan.created' => fn () => $this->catalog()->createPlan($outsider, ['key' => 'q', 'name_ar' => 'q']),
            'plan.updated' => fn () => $this->catalog()->updatePlan($outsider, $plan, ['name_ar' => 'x']),
            'plan.activated' => fn () => $this->catalog()->activate($outsider, $plan),
            'plan.disabled' => fn () => $this->catalog()->disable($outsider, $plan),
            'plan.archived' => fn () => $this->catalog()->archive($outsider, $plan),
            'plan.price_versioned' => fn () => $this->pricing()->addPriceVersion($outsider, $plan, ['currency' => 'USD', 'sell_price' => '9.00']),
            'plan.mapping_added' => fn () => $this->mapping()->addMapping($outsider, $plan, $this->product('roam-200-0526', 'CY')),
            'plan.mapping_removed' => fn () => $this->mapping()->removeMapping($outsider, $mapping),
        ];

        foreach ($attempts as $action => $call) {
            try {
                $call();
                $this->fail("{$action} was allowed for a non-holder");
            } catch (PlanCatalogException $e) {
                $this->assertSame('plan_forbidden', $e->getMessage(), $action);
            }
            $this->assertDatabaseHas('audit_events', ['module' => 'accounts', 'action' => $action, 'result' => 'denied']);
        }

        // Nothing the outsider attempted took effect.
        $this->assertSame(1, CommercialPlan::count());
        $this->assertSame(CommercialPlan::STATUS_DRAFT, $plan->fresh()->status);
        $this->assertSame(1, $plan->prices()->count());
        $this->assertSame(1, $plan->providerMappings()->count());
    }

    // removeMapping, happy path: a holder removes a mapping and it is audited.
    public function test_a_holder_removes_a_mapping(): void
    {
        $actor = $this->manager();
        $plan = $this->catalog()->createPlan($actor, ['key' => 'p', 'name_ar' => 'p']);
        $mapping = $this->mapping()->addMapping($actor, $plan, $this->product('roam-100-0526', 'CY'));

        $this->mapping()->removeMapping($actor, $mapping);

        $this->assertSame(0, $plan->providerMappings()->count());
        $this->assertDatabaseHas('audit_events', ['module' => 'accounts', 'action' => 'plan.mapping_removed', 'result' => 'success']);
    }

    // EXPLICIT_ONLY means admin does not inherit it: an administrator with no
    // NAMED grant cannot manage the catalog; a named grant enables it. (Setting a
    // selling price is a money decision, never a role-shaped convenience.)
    public function test_an_admin_does_not_inherit_the_permission_but_a_named_grant_enables_it(): void
    {
        $admin = User::factory()->create();
        $admin->forceFill(['role' => User::ROLE_ADMIN])->save();

        try {
            $this->catalog()->createPlan($admin->fresh(), ['key' => 'p', 'name_ar' => 'p']);
            $this->fail('an admin managed the catalog without a named grant');
        } catch (PlanCatalogException $e) {
            $this->assertSame('plan_forbidden', $e->getMessage());
        }
        $this->assertDatabaseCount('commercial_plans', 0);

        app(PlatformPermissionService::class)->bootstrapGrant(
            $admin->fresh(),
            PlatformPermissionService::PLANS_MANAGE,
            new GrantExplicitPermissionCommand,
        );
        $plan = $this->catalog()->createPlan($admin->fresh(), ['key' => 'p', 'name_ar' => 'p']);
        $this->assertSame(CommercialPlan::STATUS_DRAFT, $plan->status);
    }

    // Concern B — the DB, not just the service, forbids two OPEN price versions
    // for one (plan, currency). The service's lockForUpdate cannot lock a row
    // that does not exist yet, so two concurrent first-ever writers would both
    // insert an open row; the generated-column unique index rejects the loser.
    public function test_the_database_rejects_a_second_open_price_for_one_plan_and_currency(): void
    {
        $actor = $this->manager();
        $plan = $this->catalog()->createPlan($actor, ['key' => 'p', 'name_ar' => 'p']);
        $this->pricing()->addPriceVersion($actor, $plan, ['currency' => 'EUR', 'sell_price' => '45.00']);

        // A raw second open row (simulating the concurrent insert that slips past
        // the lock) is refused by the generated-column unique index itself — not
        // merely by some query error.
        $this->expectException(UniqueConstraintViolationException::class);
        CommercialPlan::getConnectionResolver()->connection()->table('commercial_plan_prices')->insert([
            'commercial_plan_id' => $plan->id, 'currency' => 'EUR', 'minor_unit_exponent' => 2,
            'sell_price_minor' => 5000, 'billing_cycle' => 'monthly',
            'effective_from' => now(), 'effective_to' => null,
        ]);
    }

    // Concern B (#4) — the one-open guarantee also covers currency-LESS legacy
    // prices, which key on '' rather than a real three-letter code.
    public function test_the_database_rejects_a_second_open_currency_less_price(): void
    {
        $actor = $this->manager();
        $plan = $this->catalog()->createPlan($actor, ['key' => 'p', 'name_ar' => 'p']);
        $conn = CommercialPlan::getConnectionResolver()->connection();
        $conn->table('commercial_plan_prices')->insert([
            'commercial_plan_id' => $plan->id, 'currency' => null, 'minor_unit_exponent' => 2,
            'sell_price_minor' => 6500, 'billing_cycle' => 'monthly', 'effective_from' => now(), 'effective_to' => null,
        ]);
        $this->expectException(UniqueConstraintViolationException::class);
        $conn->table('commercial_plan_prices')->insert([
            'commercial_plan_id' => $plan->id, 'currency' => null, 'minor_unit_exponent' => 2,
            'sell_price_minor' => 6500, 'billing_cycle' => 'monthly', 'effective_from' => now(), 'effective_to' => null,
        ]);
    }

    // Concern C / review #1 — a CLOSED version's window is frozen, and a price
    // row is never deleted. Only closing an open row (null → a value) is allowed.
    public function test_a_closed_price_window_cannot_move_and_a_price_cannot_be_deleted(): void
    {
        $actor = $this->manager();
        $plan = $this->catalog()->createPlan($actor, ['key' => 'p', 'name_ar' => 'p']);
        $t0 = Carbon::create(2026, 1, 1, 0, 0, 0, 'UTC');
        $t1 = Carbon::create(2026, 6, 1, 0, 0, 0, 'UTC');
        $v1 = $this->pricing()->addPriceVersion($actor, $plan, ['currency' => 'EUR', 'sell_price' => '45.00', 'effective_from' => $t0]);
        $this->pricing()->addPriceVersion($actor, $plan, ['currency' => 'EUR', 'sell_price' => '50.00', 'effective_from' => $t1]);
        $v1->refresh();
        $this->assertNotNull($v1->effective_to);

        try {
            $v1->effective_to = $t0->copy()->addDay();
            $v1->save();
            $this->fail('a closed window was moved');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('commercial_plan_price_immutable: effective_to', $e->getMessage());
        }

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('commercial_plan_price_undeletable');
        $v1->fresh()->delete();
    }

    // Review #3 — the account scope resolves identically whether or not it was
    // passed with surrounding whitespace; it never silently falls back to the
    // any-account SKU.
    public function test_account_scope_is_normalised_on_resolve(): void
    {
        $actor = $this->manager();
        $plan = $this->catalog()->createPlan($actor, ['key' => 'p', 'name_ar' => 'p', 'visible_in_plan_change' => true]);
        $this->catalog()->activate($actor, $plan);
        $this->mapping()->addMapping($actor, $plan, $this->product('roam-100', 'CY'), ['direction' => 'plan_change']);
        $this->mapping()->addMapping($actor, $plan, $this->product('roam-100-acct', 'CY'), ['direction' => 'plan_change', 'account_constraint' => ' ACC-1 ']);

        $query = app(CommercialCatalogQuery::class);
        // Stored trimmed as 'ACC-1'; a query with surrounding spaces still hits it.
        $resolved = $query->resolveProviderMapping($plan, 'plan_change', 'CY', '  ACC-1  ');
        $this->assertFalse($resolved['ambiguous']);
        $this->assertSame('roam-100-acct', $resolved['mapping']->product->product_id);
    }

    // Review #6 — several mapping rows that all point at ONE SKU are not an
    // ambiguity; a duplicate mapping is refused rather than faking one.
    public function test_rows_for_one_sku_are_not_ambiguous_and_duplicates_are_refused(): void
    {
        $actor = $this->manager();
        $plan = $this->catalog()->createPlan($actor, ['key' => 'p', 'name_ar' => 'p']);
        $product = $this->product('roam-100-0526', 'CY');
        // 'both' and then 'plan_change' for the SAME plan+product — two rows, one SKU.
        $this->mapping()->addMapping($actor, $plan, $product, ['direction' => 'both']);
        $this->mapping()->addMapping($actor, $plan, $product, ['direction' => 'plan_change']);

        $query = app(CommercialCatalogQuery::class);
        $resolved = $query->resolveProviderMapping($plan, 'plan_change', 'CY');
        $this->assertFalse($resolved['ambiguous'], 'one SKU via two rows was treated as ambiguous');
        $this->assertSame($product->id, $resolved['mapping']->provider_product_id);

        // An exact duplicate row is refused by name.
        $this->expectException(PlanCatalogException::class);
        $this->expectExceptionMessage('mapping_duplicate');
        $this->mapping()->addMapping($actor, $plan, $product, ['direction' => 'both']);
    }

    // A closed version never collides — unbounded history of the same currency
    // is allowed, only one of them open.
    public function test_many_closed_price_versions_of_one_currency_coexist(): void
    {
        $actor = $this->manager();
        $plan = $this->catalog()->createPlan($actor, ['key' => 'p', 'name_ar' => 'p']);
        $t = Carbon::create(2026, 1, 1, 0, 0, 0, 'UTC');
        for ($i = 0; $i < 5; $i++) {
            $this->pricing()->addPriceVersion($actor, $plan, ['currency' => 'EUR', 'sell_price' => (string) (40 + $i).'.00', 'effective_from' => $t->copy()->addMonths($i)]);
        }
        $this->assertSame(5, $plan->prices()->where('currency', 'EUR')->count());
        $this->assertSame(1, $plan->prices()->where('currency', 'EUR')->whereNull('effective_to')->count());
    }

    // Concern C — negative cost and negative tax are refused; only sell was
    // guarded before. Money is never stored negative.
    public function test_negative_cost_and_tax_are_refused(): void
    {
        $actor = $this->manager();
        $plan = $this->catalog()->createPlan($actor, ['key' => 'p', 'name_ar' => 'p']);

        try {
            $this->pricing()->addPriceVersion($actor, $plan, ['currency' => 'EUR', 'sell_price' => '45.00', 'cost' => '-1.00']);
            $this->fail('a negative cost was accepted');
        } catch (PlanCatalogException $e) {
            $this->assertSame('price_cost_negative', $e->getMessage());
        }
        try {
            $this->pricing()->addPriceVersion($actor, $plan, ['currency' => 'EUR', 'sell_price' => '45.00', 'tax' => '-1.00']);
            $this->fail('a negative tax was accepted');
        } catch (PlanCatalogException $e) {
            $this->assertSame('price_tax_negative', $e->getMessage());
        }
        $this->assertDatabaseCount('commercial_plan_prices', 0);
    }

    // A fractional/garbage tax rate and a garbage billing cycle are refused; the
    // `tax` input is a major-unit decimal, stored into the tax_minor column.
    public function test_tax_rate_and_billing_cycle_are_validated_and_tax_is_a_major_unit(): void
    {
        $actor = $this->manager();
        $plan = $this->catalog()->createPlan($actor, ['key' => 'p', 'name_ar' => 'p']);

        try {
            $this->pricing()->addPriceVersion($actor, $plan, ['currency' => 'EUR', 'sell_price' => '45.00', 'tax_rate_bp' => 12.5]);
            $this->fail('a fractional tax rate was accepted');
        } catch (PlanCatalogException $e) {
            $this->assertSame('price_tax_rate_invalid', $e->getMessage());
        }
        try {
            $this->pricing()->addPriceVersion($actor, $plan, ['currency' => 'EUR', 'sell_price' => '45.00', 'billing_cycle' => '12.5']);
            $this->fail('a garbage billing cycle was accepted');
        } catch (PlanCatalogException $e) {
            $this->assertSame('price_billing_cycle_invalid', $e->getMessage());
        }

        $price = $this->pricing()->addPriceVersion($actor, $plan, ['currency' => 'EUR', 'sell_price' => '45.00', 'tax' => '1.50', 'tax_rate_bp' => 1900]);
        $this->assertSame(150, $price->tax_minor);
        $this->assertSame(1900, $price->tax_rate_bp);
    }

    // Concern C — an absurd magnitude is rejected, not silently overflowed to a
    // float that would corrupt the stored minor value.
    public function test_an_overflowing_amount_is_refused(): void
    {
        try {
            MinorUnits::toMinor(str_repeat('9', 25), 2);
            $this->fail('an overflowing amount was accepted');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame('minor_units_overflow', $e->getMessage());
        }

        // Boundary at exponent 2: 16 whole digits (16+2=18) is the most that fits
        // int64; 17 (17+2=19) overflows and is refused.
        $this->assertSame(9999999999999999 * 100, MinorUnits::toMinor(str_repeat('9', 16), 2));
        try {
            MinorUnits::toMinor(str_repeat('9', 17), 2);
            $this->fail('17 whole digits at exponent 2 was accepted');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame('minor_units_overflow', $e->getMessage());
        }

        $actor = $this->manager();
        $plan = $this->catalog()->createPlan($actor, ['key' => 'p', 'name_ar' => 'p']);
        $this->expectException(PlanCatalogException::class);
        $this->expectExceptionMessage('price_sell_invalid');
        $this->pricing()->addPriceVersion($actor, $plan, ['currency' => 'EUR', 'sell_price' => str_repeat('9', 25)]);
    }

    // Concern D — a query for an unknown operation direction is rejected, never
    // silently treated as plan_change or served by a 'both' mapping.
    public function test_an_unknown_operation_direction_is_rejected(): void
    {
        $query = app(CommercialCatalogQuery::class);
        foreach (['', 'both', 'garbage', 'PLAN_CHANGE'] as $bad) {
            try {
                $query->plansForDirection($bad);
                $this->fail("direction '{$bad}' was accepted by plansForDirection");
            } catch (PlanCatalogException $e) {
                $this->assertSame('unknown_direction', $e->getMessage());
            }
        }
        $this->expectException(PlanCatalogException::class);
        $this->expectExceptionMessage('unknown_direction');
        $query->offer('both', 'EUR', 'CY');
    }

    // Concern A — when several SKUs remain eligible at the winning precedence
    // tier, the resolver never guesses: it reports the ambiguity and withholds.
    // An account-specific mapping then settles it to exactly one.
    public function test_several_eligible_skus_are_an_ambiguity_not_an_arbitrary_pick(): void
    {
        $actor = $this->manager();
        $plan = $this->catalog()->createPlan($actor, ['key' => 'p', 'name_ar' => 'p', 'visible_in_plan_change' => true]);
        $this->catalog()->activate($actor, $plan);
        $this->pricing()->addPriceVersion($actor, $plan, ['currency' => 'EUR', 'sell_price' => '45.00']);
        // Two any-account SKUs serve the same plan/region/direction — the legacy
        // shape (an old and a current SKU), genuinely ambiguous for a write.
        $this->mapping()->addMapping($actor, $plan, $this->product('roam-100', 'CY'), ['direction' => 'plan_change']);
        $this->mapping()->addMapping($actor, $plan, $this->product('roam-100-0526', 'CY'), ['direction' => 'plan_change']);

        $query = app(CommercialCatalogQuery::class);
        $this->assertNull($query->providerMappingFor($plan, 'plan_change', 'CY'), 'an arbitrary SKU was chosen');
        $this->assertTrue($query->resolveProviderMapping($plan, 'plan_change', 'CY')['ambiguous']);

        $validator = app(CatalogIntegrityValidator::class);
        $reasons = $validator->publishability($plan, 'plan_change', 'EUR', 'CY')['reasons'];
        $this->assertContains('provider_mapping_ambiguous', $reasons);
        $this->assertNotContains('no_provider_mapping', $reasons);

        // An ambiguous plan is withheld from an offer — visibility is not
        // executable eligibility.
        $this->assertSame([], $query->offer('plan_change', 'EUR', 'CY'));

        // Account context settles it: the account-specific mapping wins outright.
        $this->mapping()->addMapping($actor, $plan, $this->product('roam-100-acct', 'CY'), ['direction' => 'plan_change', 'account_constraint' => 'ACC-1']);
        $resolved = $query->resolveProviderMapping($plan, 'plan_change', 'CY', 'ACC-1');
        $this->assertFalse($resolved['ambiguous']);
        $this->assertSame('roam-100-acct', $resolved['mapping']->product->product_id);
    }

    // Gate review #1 — account-specific precedence crosses PLANS. Product X is
    // mapped globally to plan A and to plan B only for ACC-1. For ACC-1 the
    // override wins and ONLY B is offered (not both); for another account the
    // global A is offered. One provider product resolves to one plan per account.
    public function test_account_override_redirects_a_product_across_plans(): void
    {
        $actor = $this->manager();
        $a = $this->catalog()->createPlan($actor, ['key' => 'plan-a', 'name_ar' => 'أ', 'data_allowance_gb' => 100, 'visible_in_plan_change' => true]);
        $b = $this->catalog()->createPlan($actor, ['key' => 'plan-b', 'name_ar' => 'ب', 'is_unlimited' => true, 'visible_in_plan_change' => true]);
        $this->catalog()->activate($actor, $a);
        $this->catalog()->activate($actor, $b);
        $this->pricing()->addPriceVersion($actor, $a, ['currency' => 'EUR', 'sell_price' => '45.00']);
        $this->pricing()->addPriceVersion($actor, $b, ['currency' => 'EUR', 'sell_price' => '55.00']);
        $x = $this->product('roam-shared-0526', 'CY');
        $this->mapping()->addMapping($actor, $a, $x, ['direction' => 'plan_change']);                                   // global → A
        $this->mapping()->addMapping($actor, $b, $x, ['direction' => 'plan_change', 'account_constraint' => 'ACC-1']);  // ACC-1 → B

        $query = app(CommercialCatalogQuery::class);

        // ACC-1: the override redirects product X to B; A is withheld. Exactly one
        // plan is offered, and it is B. (Before the fix, BOTH A and B were offered
        // for the same product X.)
        $acc1 = $query->offer('plan_change', 'EUR', 'CY', 'ACC-1');
        $this->assertCount(1, $acc1, 'product X was offered under two plans for one account');
        $this->assertSame('plan-b', $acc1[0]['plan']['key']);
        // A's claim on X is a clean withhold (overridden), not an ambiguity.
        $this->assertFalse($query->resolveProviderMapping($a, 'plan_change', 'CY', 'ACC-1')['ambiguous']);
        $this->assertNull($query->providerMappingFor($a, 'plan_change', 'CY', 'ACC-1'), 'A kept product X despite the override');

        // A different account has no override: the global mapping offers A only.
        $acc2 = $query->offer('plan_change', 'EUR', 'CY', 'ACC-2');
        $this->assertCount(1, $acc2);
        $this->assertSame('plan-a', $acc2[0]['plan']['key']);
    }

    // Gate review #2 — the DB forbids a duplicate mapping even in the GLOBAL
    // (null account) scope, which a nullable-column unique index would not.
    public function test_the_database_rejects_a_duplicate_global_mapping(): void
    {
        $actor = $this->manager();
        $plan = $this->catalog()->createPlan($actor, ['key' => 'p', 'name_ar' => 'p']);
        $product = $this->product('roam-100-0526', 'CY');
        $this->mapping()->addMapping($actor, $plan, $product, ['direction' => 'plan_change']);

        // A raw duplicate global row (bypassing the service's locked guard) is
        // refused by the generated account_key unique index.
        $this->expectException(UniqueConstraintViolationException::class);
        CommercialPlan::getConnectionResolver()->connection()->table('commercial_plan_provider_map')->insert([
            'commercial_plan_id' => $plan->id, 'provider_product_id' => $product->id,
            'region_code' => 'CY', 'direction' => 'plan_change', 'account_constraint' => null,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    // Gate review #2 — a cross-plan overlap that only a direct write could create
    // (different directions, same product, different plans) is not a literal key
    // collision, so the RESOLVER fails safe: it withholds and reports ambiguity
    // rather than pick a plan.
    public function test_a_cross_plan_product_overlap_is_withheld_not_guessed(): void
    {
        $actor = $this->manager();
        $a = $this->catalog()->createPlan($actor, ['key' => 'plan-a', 'name_ar' => 'أ', 'visible_in_plan_change' => true]);
        $b = $this->catalog()->createPlan($actor, ['key' => 'plan-b', 'name_ar' => 'ب', 'visible_in_plan_change' => true]);
        $this->catalog()->activate($actor, $a);
        $this->catalog()->activate($actor, $b);
        $this->pricing()->addPriceVersion($actor, $a, ['currency' => 'EUR', 'sell_price' => '45.00']);
        $this->pricing()->addPriceVersion($actor, $b, ['currency' => 'EUR', 'sell_price' => '55.00']);
        $x = $this->product('roam-shared-0526', 'CY');
        $this->mapping()->addMapping($actor, $a, $x, ['direction' => 'plan_change']); // global → A (plan_change)
        // A direct write the service would have refused as ambiguous: X → B 'both', global.
        CommercialPlan::getConnectionResolver()->connection()->table('commercial_plan_provider_map')->insert([
            'commercial_plan_id' => $b->id, 'provider_product_id' => $x->id,
            'region_code' => 'CY', 'direction' => 'both', 'account_constraint' => null,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $query = app(CommercialCatalogQuery::class);
        $this->assertTrue($query->resolveProviderMapping($a, 'plan_change', 'CY')['ambiguous']);
        $this->assertSame([], $query->offer('plan_change', 'EUR', 'CY'), 'an overlapping product was offered');
    }

    // Concern A — a mapping must point at a subscription product, not an access
    // fee / Standby / data block, and its region must match the product's.
    public function test_a_mapping_rejects_a_non_subscription_product_and_a_region_mismatch(): void
    {
        $actor = $this->manager();
        $plan = $this->catalog()->createPlan($actor, ['key' => 'p', 'name_ar' => 'p']);

        $fee = ProviderProduct::create([
            'product_id' => 'cy-priority-terminal-access', 'region_code' => 'CY', 'currency' => 'EUR',
            'product_type' => ProviderProduct::TYPE_ACCESS_FEE, 'is_unlimited' => false,
        ]);
        try {
            $this->mapping()->addMapping($actor, $plan, $fee);
            $this->fail('an access-fee product was mapped as a plan');
        } catch (PlanCatalogException $e) {
            $this->assertSame('mapping_product_not_subscription', $e->getMessage());
        }

        $cyProduct = $this->product('roam-100-0526', 'CY');
        $this->expectException(PlanCatalogException::class);
        $this->expectExceptionMessage('mapping_region_mismatch');
        $this->mapping()->addMapping($actor, $plan, $cyProduct, ['region_code' => 'GR']);
    }
}
