<?php

declare(strict_types=1);

namespace Tests\Feature\Plans;

use App\Modules\Accounts\Models\AccountProviderPlanReading;
use App\Modules\Accounts\Models\CommercialPlan;
use App\Modules\Accounts\Models\ProviderProduct;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\Plans\CommercialCatalogQuery;
use App\Modules\Accounts\Services\Plans\PlanCatalogException;
use App\Modules\Accounts\Services\Plans\PlanCatalogService;
use App\Modules\Accounts\Services\Plans\PlanConfigurationService;
use App\Modules\Accounts\Services\Plans\PlanProviderMappingService;
use App\Modules\Accounts\Services\Plans\ProviderPlanIdentity;
use App\Modules\Accounts\Services\Plans\ProviderProductClassificationService;
use App\Modules\Accounts\ValueObjects\ProviderDataBlockProducts;
use App\Modules\Accounts\ValueObjects\ProviderPlanValue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\Plans\DataBlockPlanFixture;
use Tests\TestCase;

/**
 * Local and Global Priority, recognised from the products M2049's read showed
 * (2026-10-31), and kept apart from the fixed plans LEVANT already sells.
 *
 * A Priority line's subscription is its terminal access fee. Before this, an
 * access fee could map to no plan, so LEVANT could never name the plan of a
 * Priority line; now a data-block plan maps to a `data_block_base` — and
 * nothing else does, in either direction.
 */
final class PriorityProviderRecognitionTest extends TestCase
{
    use DataBlockPlanFixture;
    use RefreshDatabase;

    private const LOCAL_BASE = 'cy-consumer-local-priority-terminal-access-fee';

    private const LOCAL_50 = 'cy-consumer-local-priority-50gb-data-block';

    private const LOCAL_500 = 'cy-consumer-local-priority-500gb-data-block';

    private const LOCAL_TOP_UP = 'cy-consumer-local-priority-50gb-data-topup';

    private const GLOBAL_BASE = 'cy-consumer-global-priority-terminal-access-fee';

    private const GLOBAL_500 = 'cy-consumer-global-priority-500gb-data-block';

    protected function setUp(): void
    {
        parent::setUp();
        config(['accounts.dynamic_plans_enabled' => true]);
    }

    public function test_priority_ids_name_no_package_and_are_not_on_the_fixed_plan_write_list(): void
    {
        foreach (array_keys(ProviderDataBlockProducts::all()) as $id) {
            $classification = ProviderPlanValue::classify($id, null);
            $this->assertNull($classification->package(), $id.' must not price as 65 / 130');
            $this->assertFalse($classification->isTrustedForProviderWrite(), $id.' must open no fixed-plan write');
            $this->assertArrayNotHasKey($id, ProviderPlanValue::knownProductIds());
        }
        // The read showed both families' blocks, by size.
        $this->assertSame([50 => self::LOCAL_50, 500 => self::LOCAL_500], ProviderDataBlockProducts::blocksOf(ProviderDataBlockProducts::FAMILY_LOCAL));
        $this->assertSame([50, 500], array_keys(ProviderDataBlockProducts::blocksOf(ProviderDataBlockProducts::FAMILY_GLOBAL)));
        $this->assertNull(ProviderDataBlockProducts::recognized(strtoupper(self::LOCAL_BASE)), 'only the id exactly as read');
    }

    /**
     * Whatever wording Starlink gives a Priority product — its 2026-12-01
     * rename included — no description makes it Roam.
     */
    public function test_no_description_makes_a_priority_product_a_roam_plan(): void
    {
        foreach (['Roam 100GB', 'Roam - Unlimited', 'التجوال - 100 غيغابايت'] as $words) {
            $this->assertNull(ProviderPlanValue::classify(self::LOCAL_BASE, $words)->package(), $words);
        }
        // The control: the same words on an unknown id still name the plan.
        $this->assertSame('100gb', ProviderPlanValue::classify('cy-some-other-plan', 'Roam 100GB')->package());
    }

    /**
     * A recognised id classified by a person before the server knew it is
     * approved by its recognition alone: a Priority access fee once classified
     * as a fixed plan's subscription is not one, and maps to no fixed plan.
     */
    public function test_an_earlier_classification_of_a_recognised_id_counts_for_nothing(): void
    {
        $preClassified = $this->classifiedProduct(self::LOCAL_BASE, ProviderProduct::TYPE_SUBSCRIPTION_PLAN);
        $this->assertFalse($preClassified->isSubscriptionPlan());
        $this->assertFalse($preClassified->isDataBlockBase(), 'it is not a base either until its type is the read one');
        $fixed = app(PlanCatalogService::class)->createPlan($this->planManager(), ['key' => 'roam-pre', 'name_ar' => 'تجوال', 'data_allowance_gb' => 100]);
        $this->assertMappingRefused('mapping_product_not_subscription', $fixed, $preClassified);
        // Nor does a person's classification approve a recognised id as a
        // type the read did not show.
        $this->assertFalse($this->classifiedProduct(self::LOCAL_500, ProviderProduct::TYPE_DATA_BLOCK_BASE)->isDataBlockBase());
    }

    public function test_a_recognised_product_is_approved_without_a_person_and_an_unrecognised_one_is_not(): void
    {
        $recognized = $this->product(self::LOCAL_BASE, ProviderProduct::TYPE_DATA_BLOCK_BASE);
        $this->assertTrue($recognized->isDataBlockBase());
        $this->assertFalse($recognized->isSubscriptionPlan());

        $unreviewed = $this->product('cy-another-priority-terminal-access-fee', ProviderProduct::TYPE_DATA_BLOCK_BASE);
        $this->assertFalse($unreviewed->isDataBlockBase(), 'a type set without a reviewer or a recognised id grants nothing');

        // A recognised id carrying ANOTHER type is not approved as that type
        // by the recognition: Starlink showed it as a base.
        $retyped = $this->product(self::LOCAL_500, ProviderProduct::TYPE_DATA_BLOCK_BASE);
        $this->assertFalse($retyped->isDataBlockBase());
    }

    public function test_a_data_block_plan_maps_only_to_a_data_block_base_and_a_fixed_plan_never_does(): void
    {
        $plan = $this->dataBlockPlan(productId: self::LOCAL_BASE);
        $this->assertSame(self::LOCAL_BASE, $plan->providerMappings()->first()->product->product_id);

        $roam = $this->classifiedProduct('cy-subscription-roam-test');
        $other = $this->dataBlockPlan(key: 'global-priority', productId: 'cy-consumer-global-priority-terminal-access-fee');
        $this->assertMappingRefused('mapping_product_not_data_block_base', $other, $roam);
        $this->assertMappingRefused('mapping_product_not_data_block_base', $other, $this->product(self::LOCAL_TOP_UP, ProviderProduct::TYPE_DATA_TOP_UP));

        $fixed = app(PlanCatalogService::class)->createPlan($this->planManager(), [
            'key' => 'roam-200', 'name_ar' => 'تجوال 200', 'data_allowance_gb' => 200, 'visible_in_plan_change' => true,
        ]);
        $this->assertMappingRefused('mapping_product_not_subscription', $fixed, ProviderProduct::query()->where('product_id', self::LOCAL_BASE)->firstOrFail());
        // The control: a subscription still maps to a fixed plan.
        app(PlanProviderMappingService::class)->addMapping($this->planManager(), $fixed, $roam);
        $this->assertSame(1, $fixed->providerMappings()->count());
    }

    public function test_a_priority_line_resolves_to_its_data_block_plan_and_to_no_fixed_plan(): void
    {
        $plan = $this->dataBlockPlan(productId: self::LOCAL_BASE);
        $account = StarlinkAccount::createWithNumber(['account_number' => 'M2049', 'type' => 'legacy']);
        $account->forceFill(['financial_value_amount' => '65.00'])->saveQuietly();

        $this->assertSame($plan->id, app(CommercialCatalogQuery::class)->planForProduct(self::LOCAL_BASE, 'M2049')?->id);

        AccountProviderPlanReading::query()->forceCreate([
            'starlink_account_id' => $account->id, 'product_id' => self::LOCAL_BASE,
            'service_line_id' => 'SL-DF-17356958-50867-26', 'subscription_reference_id' => '1afaf4aa-d347-4c1c-9cfd-7f2ffdcbb337',
            'observed_at' => now(),
        ]);
        $this->assertSame($plan->id, app(ProviderPlanIdentity::class)->current($account->fresh())?->id);
        $this->assertSame('65.00', (string) $account->fresh()->financial_value_amount, 'naming the plan moves no money');

        // A mapping can only be added through the service, so put one there by
        // hand: a base mapped to a FIXED plan still resolves to nothing.
        $fixed = app(PlanCatalogService::class)->createPlan($this->planManager(), ['key' => 'roam-x', 'name_ar' => 'تجوال', 'data_allowance_gb' => 100]);
        $plan->providerMappings()->update(['commercial_plan_id' => $fixed->id]);
        $this->assertNull(app(CommercialCatalogQuery::class)->planForProduct(self::LOCAL_BASE, 'M2049'));
    }

    public function test_a_block_rule_takes_only_an_approved_block_of_its_own_size(): void
    {
        $plan = $this->dataBlockPlan(productId: self::LOCAL_BASE);
        $rules = app(PlanConfigurationService::class);
        $block500 = $this->product(self::LOCAL_500, ProviderProduct::TYPE_DATA_BLOCK);
        $topUp = $this->product(self::LOCAL_TOP_UP, ProviderProduct::TYPE_DATA_TOP_UP);

        $rule = $rules->setBlockRule($this->planManager(), $plan, ['block_size_gb' => 500, 'min_quantity' => 0, 'max_quantity' => 40, 'provider_product_id' => $block500->id]);
        $this->assertSame($block500->id, $rule->provider_product_id, 'a recognised block needs no reviewer');

        $this->assertRuleRefused('block_product_size_mismatch', $plan, 50, $block500->id);
        $this->assertRuleRefused('block_product_not_data_block', $plan, 50, $topUp->id);

        // An unrecognised block an administrator classified, whose read size
        // says 1000 GB: never behind the 50 GB rule.
        $classified = $this->classifiedProduct('cy-unseen-priority-1tb-data-block', ProviderProduct::TYPE_DATA_BLOCK);
        $classified->forceFill(['metadata' => ['data_amount_bytes' => 1_000_000_000_000]])->save();
        $this->assertRuleRefused('block_product_size_mismatch', $plan, 50, $classified->id);
    }

    public function test_a_recognised_id_cannot_be_reclassified_and_the_new_types_can_be_given_to_others(): void
    {
        $service = app(ProviderProductClassificationService::class);
        $recognized = $this->product(self::LOCAL_BASE, ProviderProduct::TYPE_DATA_BLOCK_BASE);
        try {
            $service->classify($this->planManager(), $recognized, ProviderProduct::TYPE_SUBSCRIPTION_PLAN, 100, false);
            $this->fail('a recognised Priority id was reclassified');
        } catch (PlanCatalogException $e) {
            $this->assertSame('provider_product_classification_protected', $e->getMessage());
        }
        $this->assertSame(ProviderProduct::TYPE_DATA_BLOCK_BASE, $recognized->fresh()->product_type);

        $captured = $this->product('cy-business-terminal-access-fee', ProviderProduct::TYPE_UNKNOWN);
        $classified = $service->classify($this->planManager(), $captured, ProviderProduct::TYPE_DATA_BLOCK_BASE, null, false);
        $this->assertTrue($classified->isDataBlockBase());
        $topUp = $service->classify($this->planManager(), $this->product('cy-business-50gb-data-topup', ProviderProduct::TYPE_UNKNOWN), ProviderProduct::TYPE_DATA_TOP_UP, null, false);
        $this->assertFalse($topUp->isApprovedDataBlock(), 'a top-up is never a recurring block');
    }

    /**
     * A block belongs with the plan's base: the same region, the same Priority
     * family — checked against every base the plan maps, when a block is
     * attached AND when a base is mapped beside blocks already named. The
     * server's own rule; the Extension's catalogue check is only the second
     * line.
     */
    public function test_a_block_rule_takes_only_a_block_of_its_bases_family_and_region(): void
    {
        $local = $this->dataBlockPlan(productId: self::LOCAL_BASE);
        $global = $this->dataBlockPlan(key: 'global-priority', productId: self::GLOBAL_BASE);
        $local50 = $this->product(self::LOCAL_50, ProviderProduct::TYPE_DATA_BLOCK);
        $local500 = $this->product(self::LOCAL_500, ProviderProduct::TYPE_DATA_BLOCK);
        $global500 = $this->product(self::GLOBAL_500, ProviderProduct::TYPE_DATA_BLOCK);

        // Local ↔ Global, both ways.
        $this->assertRuleRefused('block_product_family_mismatch', $local, 500, $global500->id);
        $this->assertRuleRefused('block_product_family_mismatch', $global, 500, $local500->id);
        // CY ↔ GR: the same SKU read in another region is another row.
        $greek500 = $this->product(self::LOCAL_500, ProviderProduct::TYPE_DATA_BLOCK, 'GR');
        $this->assertRuleRefused('block_product_region_mismatch', $local, 500, $greek500->id);
        // A block nobody has read cannot show its family: refused, not inferred.
        $unseen = $this->classifiedProduct('cy-consumer-local-priority-1tb-data-block', ProviderProduct::TYPE_DATA_BLOCK);
        $this->assertRuleRefused('block_product_family_unknown', $local, 1000, $unseen->id);
        // A plan with no base cannot say what its blocks belong to.
        $bare = app(PlanCatalogService::class)->createPlan($this->planManager(), [
            'key' => 'bare-priority', 'name_ar' => 'أولوية بلا أساس', 'configuration_kind' => CommercialPlan::KIND_DATA_BLOCKS,
            'pricing_method' => CommercialPlan::PRICING_COMPONENT, 'min_total_blocks' => 1,
        ]);
        $this->assertRuleRefused('block_product_base_unmapped', $bare, 500, $local500->id);

        // Control: each family's own blocks attach.
        $rules = app(PlanConfigurationService::class);
        $rules->setBlockRule($this->planManager(), $local, ['block_size_gb' => 50, 'min_quantity' => 0, 'max_quantity' => 9, 'provider_product_id' => $local50->id]);
        $rules->setBlockRule($this->planManager(), $local, ['block_size_gb' => 500, 'min_quantity' => 0, 'max_quantity' => 40, 'provider_product_id' => $local500->id]);
        $rules->setBlockRule($this->planManager(), $global, ['block_size_gb' => 500, 'min_quantity' => 0, 'max_quantity' => 40, 'provider_product_id' => $global500->id]);

        // Ambiguous: a second base beside blocks already named — another
        // family, or the same base in another region — is refused, so the plan
        // never names a block that fits one of its bases and not the other.
        $globalBase = ProviderProduct::query()->where('product_id', self::GLOBAL_BASE)->sole();
        $this->assertMappingRefused('block_product_family_mismatch', $local, $globalBase);
        $greekBase = $this->product(self::LOCAL_BASE, ProviderProduct::TYPE_DATA_BLOCK_BASE, 'GR');
        $this->assertMappingRefused('block_product_region_mismatch', $local, $greekBase);
        $this->assertSame(1, $local->providerMappings()->count());
        // ... and a plan mapped to two regions before any block can take none.
        $twoRegions = $this->dataBlockPlan(key: 'two-regions', productId: 'cy-priority-two-regions-test');
        $twoRegions->providerMappings()->delete();
        $mappings = app(PlanProviderMappingService::class);
        $mappings->addMapping($this->planManager(), $twoRegions, ProviderProduct::query()->where('product_id', self::LOCAL_BASE)->where('region_code', 'CY')->sole(), ['direction' => 'plan_change', 'account_constraint' => 'M1']);
        $mappings->addMapping($this->planManager(), $twoRegions, $greekBase, ['direction' => 'plan_change', 'account_constraint' => 'M2']);
        $this->assertRuleRefused('block_product_region_mismatch', $twoRegions, 500, $local500->id);
        $this->assertRuleRefused('block_product_region_mismatch', $twoRegions, 500, $greek500->id);
    }

    private function product(string $productId, string $type, ?string $region = null): ProviderProduct
    {
        return ProviderProduct::create([
            'product_id' => $productId, 'region_code' => $region ?? strtoupper(substr($productId, 0, 2)),
            'currency' => 'EUR', 'product_type' => $type,
        ])->fresh();
    }

    private function assertMappingRefused(string $code, CommercialPlan $plan, ProviderProduct $product): void
    {
        try {
            app(PlanProviderMappingService::class)->addMapping($this->planManager(), $plan, $product);
            $this->fail('mapping accepted: '.$product->product_id);
        } catch (PlanCatalogException $e) {
            $this->assertSame($code, $e->getMessage());
        }
    }

    private function assertRuleRefused(string $code, CommercialPlan $plan, int $size, int $productId): void
    {
        try {
            app(PlanConfigurationService::class)->setBlockRule($this->planManager(), $plan, [
                'block_size_gb' => $size, 'min_quantity' => 0, 'max_quantity' => 9, 'provider_product_id' => $productId,
            ]);
            $this->fail('block rule accepted');
        } catch (PlanCatalogException $e) {
            $this->assertSame($code, $e->getMessage());
        }
    }
}
