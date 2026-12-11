<?php

declare(strict_types=1);

namespace Tests\Feature\Plans;

use App\Modules\Accounts\Database\Seeders\LegacyPlansCatalogSeeder;
use App\Modules\Accounts\Models\CommercialPlan;
use App\Modules\Accounts\Models\CommercialPlanPrice;
use App\Modules\Accounts\Models\CommercialPlanProductMap;
use App\Modules\Accounts\Models\ProviderProduct;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\Plans\DynamicPlans;
use App\Modules\Accounts\ValueObjects\AccountPackage;
use App\Modules\Accounts\ValueObjects\ProviderPlanValue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class LegacyPlansCompatibilityTest extends TestCase
{
    use RefreshDatabase;

    // 11 — the feature flag defaults OFF.
    public function test_dynamic_plans_flag_defaults_off(): void
    {
        $this->assertFalse(DynamicPlans::enabled());
        $this->assertFalse((bool) config('accounts.dynamic_plans_enabled'));
    }

    // 15 — the legacy source of truth is untouched by this phase.
    public function test_legacy_provider_plan_value_behaviour_is_unchanged(): void
    {
        $this->assertSame(AccountPackage::ONE_HUNDRED_GB, ProviderPlanValue::packageFor('65.00'));
        $this->assertSame(AccountPackage::UNLIMITED, ProviderPlanValue::packageFor('130.00'));
        $this->assertNull(ProviderPlanValue::packageFor('95.00'));
        $this->assertSame(ProviderPlanValue::UNLIMITED, ProviderPlanValue::fromSubscription('cy-consumer-subscription-mini-mobile-regional-increased-0526', null));
        $this->assertSame(ProviderPlanValue::ONE_HUNDRED_GB, ProviderPlanValue::fromSubscription('cy-consumer-subscription-roam-100', null));
        // The exposed allow-list is exactly the five ids the write path trusts.
        $this->assertCount(5, ProviderPlanValue::knownProductIds());
    }

    // 10 + 12 — legacy plans represented in the catalog, derived from the real
    // allow-list, and the seeder is idempotent.
    public function test_legacy_seeder_represents_both_plans_and_is_idempotent(): void
    {
        $seeder = new LegacyPlansCatalogSeeder;
        $seeder->run();

        $hundred = CommercialPlan::where('key', 'legacy-100gb')->firstOrFail();
        $unlimited = CommercialPlan::where('key', 'legacy-unlimited')->firstOrFail();
        $this->assertTrue($hundred->isActive());
        $this->assertTrue($unlimited->is_unlimited);
        $this->assertSame(100, $hundred->data_allowance_gb);

        // Prices match the confirmed USD legacy figures exactly, with the
        // currency stored separately from the numeric amount.
        $this->assertSame(6500, $hundred->prices()->firstOrFail()->sell_price_minor);
        $this->assertSame(13000, $unlimited->prices()->firstOrFail()->sell_price_minor);
        $this->assertSame('USD', $hundred->prices()->firstOrFail()->currency);

        // Every known SKU became a provider product mapped to the right plan,
        // with its region taken from the id — never invented.
        foreach (ProviderPlanValue::knownProductIds() as $productId => $amount) {
            $region = strtoupper(substr($productId, 0, 2));
            $product = ProviderProduct::where('product_id', $productId)->where('region_code', $region)->first();
            $this->assertNotNull($product, "missing provider product {$productId}");
            $expectedPlan = $amount === ProviderPlanValue::ONE_HUNDRED_GB ? $hundred->id : $unlimited->id;
            $this->assertDatabaseHas('commercial_plan_provider_map', [
                'provider_product_id' => $product->id,
                'commercial_plan_id' => $expectedPlan,
                'region_code' => $region,
            ]);
        }
        $this->assertContains('CY', ProviderProduct::pluck('region_code')->all());
        $this->assertContains('GR', ProviderProduct::pluck('region_code')->all());

        // Re-run: no duplication.
        $plans = CommercialPlan::count();
        $prices = CommercialPlanPrice::count();
        $products = ProviderProduct::count();
        $maps = CommercialPlanProductMap::count();
        $seeder->run();
        $this->assertSame($plans, CommercialPlan::count());
        $this->assertSame($prices, CommercialPlanPrice::count());
        $this->assertSame($products, ProviderProduct::count());
        $this->assertSame($maps, CommercialPlanProductMap::count());

        // Even a previously captured currency-less history is not silently
        // reinterpreted by re-running the bootstrap after the owner's USD ruling.
        DB::table('commercial_plan_prices')->where('id', $hundred->prices()->firstOrFail()->id)->update(['currency' => null]);
        $seeder->run();
        $this->assertNull($hundred->prices()->firstOrFail()->fresh()->currency);
    }

    public function test_legacy_seeder_does_not_touch_accounts_or_subscriptions(): void
    {
        $before = StarlinkAccount::count();
        (new LegacyPlansCatalogSeeder)->run();
        $this->assertSame($before, StarlinkAccount::count());
    }

    // 14 — the plans domain cannot write to Starlink: it holds no network call.
    public function test_the_plans_domain_makes_no_outbound_calls(): void
    {
        $dir = app_path('Modules/Accounts/Services/Plans');
        $forbidden = ['Http::', 'file_get_contents(', 'curl_', 'fsockopen(', 'GuzzleHttp', 'change-options', '/api/webagg', '/api/auth', 'fwrite('];
        foreach (glob($dir.'/*.php') as $file) {
            $source = file_get_contents($file);
            foreach ($forbidden as $needle) {
                $this->assertStringNotContainsString($needle, $source, basename($file).' reaches the network: '.$needle);
            }
        }
    }
}
