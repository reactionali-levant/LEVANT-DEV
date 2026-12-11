<?php

declare(strict_types=1);

namespace Tests\Feature\Plans;

use App\Modules\Accounts\Models\AccountProviderDataPoolReading;
use App\Modules\Accounts\Models\CommercialPlan;
use App\Modules\Accounts\Models\CommercialPlanProductMap;
use App\Modules\Accounts\Models\CommercialPriceQuote;
use App\Modules\Accounts\Models\ProviderProduct;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\Plans\DataBlockConfigurationComparison as C;
use App\Modules\Accounts\Services\Plans\PlanConfigurationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\Support\Plans\DataBlockPlanFixture;
use Tests\TestCase;

/**
 * LEVANT's sold configuration beside the blocks Starlink renews — shown for
 * the owner's manual reconciliation (2026-10-31), never corrected. Each state
 * is pinned by a case that reaches it, and the comparison itself writes
 * nothing.
 */
final class DataBlockConfigurationComparisonTest extends TestCase
{
    use DataBlockPlanFixture;
    use RefreshDatabase;

    private const BASE = 'cy-consumer-local-priority-terminal-access-fee';

    private const B50 = 'cy-consumer-local-priority-50gb-data-block';

    private const B500 = 'cy-consumer-local-priority-500gb-data-block';

    private const POOL = 'DP-DF-ac64f567-0fe7-4255-9996-cc69e8c410b5';

    private CommercialPriceQuote $quote;

    private CommercialPlan $plan;

    protected function setUp(): void
    {
        parent::setUp();
        ['quote' => $this->quote] = $this->frozenActivationSelection([500 => 1], productId: self::BASE);
        config(['accounts.dynamic_plans_enabled' => true]);
        $this->plan = CommercialPlan::query()->findOrFail($this->quote->commercial_plan_id);
        foreach ([50 => self::B50, 500 => self::B500] as $size => $id) {
            $product = ProviderProduct::create(['product_id' => $id, 'region_code' => 'CY', 'product_type' => ProviderProduct::TYPE_DATA_BLOCK]);
            app(PlanConfigurationService::class)->setBlockRule($this->planManager(), $this->plan, [
                'block_size_gb' => $size, 'min_quantity' => 0, 'max_quantity' => 40, 'provider_product_id' => $product->id,
            ]);
        }
    }

    public function test_the_blocks_levant_sold_renewing_on_the_line_match(): void
    {
        $result = $this->compare($this->sold(), $this->pool([self::B500 => 1]));

        $this->assertSame(C::MATCHES, $result['state']);
        $this->assertNull($result['reason']);
        // The quote keeps the sizes it sold; the 50 GB size it sold none of is
        // not a block.
        $this->assertSame([['size_gb' => 500, 'quantity' => 1, 'product_id' => self::B500]], $result['levant']['blocks']);
        $this->assertSame('local_priority', $result['provider']['family']);
        $this->assertSame(500, $result['provider']['recurring'][0]['size_gb']);
    }

    public function test_another_quantity_or_another_block_differs(): void
    {
        $this->assertSame(['differs', 'recurring_blocks_differ'], $this->stateOf($this->compare($this->sold(), $this->pool([self::B500 => 2]))));
        $this->assertSame(['differs', 'recurring_blocks_differ'], $this->stateOf($this->compare($this->sold(), $this->pool([self::B500 => 1, self::B50 => 1]))));
        // A zero-unit entry is not a block: Starlink lists every size.
        $this->assertSame(['matches', null], $this->stateOf($this->compare($this->sold(), $this->pool([self::B500 => 1, self::B50 => 0]))));
    }

    public function test_a_priority_line_levant_sold_no_configuration_differs(): void
    {
        // M2049: LEVANT holds 100 GB, Starlink holds Local Priority 1 × 500.
        $account = $this->account(null);

        $result = $this->compare($account, $this->pool([self::B500 => 1]));

        $this->assertSame(['differs', 'levant_has_no_configuration'], $this->stateOf($result));
        $this->assertNull($result['levant']);
    }

    public function test_a_sold_configuration_on_a_line_without_a_pool_differs(): void
    {
        $this->assertSame(['differs', 'provider_has_no_pool'], $this->stateOf($this->compare($this->sold(), ['data_pool_id' => null, 'recurring' => [], 'current_cycle' => []])));
    }

    public function test_an_unread_pool_or_an_unnamed_block_cannot_be_compared(): void
    {
        $this->assertSame(['not_comparable', 'provider_unread'], $this->stateOf(app(C::class)->compare($this->sold(), null)));

        app(PlanConfigurationService::class)->setBlockRule($this->planManager(), $this->plan, ['block_size_gb' => 500, 'min_quantity' => 0, 'max_quantity' => 40]);
        $this->assertSame(['not_comparable', 'block_product_unmapped'], $this->stateOf($this->compare($this->sold(), $this->pool([self::B500 => 1]))));
    }

    public function test_a_line_with_no_blocks_on_either_side_is_not_a_data_block_line(): void
    {
        $this->assertNull($this->compare($this->account(null), ['data_pool_id' => null, 'recurring' => [], 'current_cycle' => []]));
        $this->assertNull(app(C::class)->compare($this->account(null), null));
    }

    public function test_the_stored_reading_answers_when_no_page_asked(): void
    {
        $account = $this->sold();
        $this->assertSame(['not_comparable', 'provider_unread'], $this->stateOf(app(C::class)->fromReading($account)));

        AccountProviderDataPoolReading::query()->forceCreate([
            'starlink_account_id' => $account->id, 'data_pool_id' => self::POOL, 'base_product_id' => self::BASE,
            'recurring_blocks' => [['product_id' => self::B500, 'units' => 1, 'unit_bytes' => 500_000_000_000]],
            'current_blocks' => [], 'observed_at' => now(),
        ]);
        $this->assertSame(['matches', null], $this->stateOf(app(C::class)->fromReading($account)));
    }

    public function test_mismatch_report_uses_confirmed_manual_package_without_changing_provider_state(): void
    {
        $account = $this->account(null, 'MANUAL-MISMATCH');
        $account->forceFill(['package' => 'unlimited', 'financial_value_amount' => '65.00',
            'manual_package_confirmed_at' => now()])->saveQuietly();
        \DB::table('account_provider_plan_readings')->insert([
            'starlink_account_id' => $account->id, 'product_id' => 'unrecognized',
            'service_line_id' => 'SL-M', 'subscription_reference_id' => 'sub-M', 'observed_at' => now(),
        ]);
        $this->assertSame(0, Artisan::call('accounts:provider-plan-mismatches', ['--json' => true, '--all' => true]));
        $rows = json_decode(Artisan::output(), true)['accounts'];
        $this->assertSame('legacy:unlimited', $rows[0]['levant_plan']);
        $this->assertSame('65.00', $account->fresh()->financial_value_amount);
    }

    public function test_the_mismatch_report_lists_m2049_and_writes_nothing(): void
    {
        $m2049 = $this->account(null, 'M2049');
        $m2049->forceFill(['financial_value_amount' => '65.00'])->saveQuietly();
        $matched = $this->sold('1400');
        foreach ([[$m2049, self::BASE], [$matched, self::BASE]] as [$account, $product]) {
            \DB::table('account_provider_plan_readings')->insert([
                'starlink_account_id' => $account->id, 'product_id' => $product, 'service_line_id' => 'SL-1', 'subscription_reference_id' => 'sub-1', 'observed_at' => now(),
            ]);
            AccountProviderDataPoolReading::query()->forceCreate([
                'starlink_account_id' => $account->id, 'data_pool_id' => self::POOL, 'base_product_id' => self::BASE,
                'recurring_blocks' => [['product_id' => self::B500, 'units' => 1, 'unit_bytes' => 500_000_000_000]], 'observed_at' => now(),
            ]);
        }
        $before = \DB::table('starlink_accounts')->orderBy('id')->get()->toArray();
        $audits = \DB::table('audit_events')->count();

        $this->assertSame(0, Artisan::call('accounts:provider-plan-mismatches', ['--json' => true]));
        $rows = json_decode(Artisan::output(), true)['accounts'];

        $this->assertSame(['M2049'], array_column($rows, 'account_number'), 'the matching account is not listed');
        $this->assertSame('legacy:100gb', $rows[0]['levant_plan']);
        $this->assertSame(self::BASE, $rows[0]['provider_product_id']);
        $this->assertSame('differs', $rows[0]['plan_state']);
        $this->assertSame('levant_has_no_configuration', $rows[0]['data_blocks_reason']);
        $this->assertSame('local_priority', $rows[0]['provider_family']);

        $this->assertSame(0, Artisan::call('accounts:provider-plan-mismatches', ['--json' => true, '--all' => true]));
        $this->assertCount(2, json_decode(Artisan::output(), true)['accounts']);
        $this->assertEquals($before, \DB::table('starlink_accounts')->orderBy('id')->get()->toArray(), 'read-only');
        $this->assertSame($audits, \DB::table('audit_events')->count());
    }

    public function test_the_panel_fix_does_not_hide_fixed_accounts_from_the_shared_comparator_or_diagnostic_report(): void
    {
        $fixed = CommercialPlan::forceCreate(['key' => 'fixed-audit', 'name_ar' => 'ثابت للتدقيق',
            'configuration_kind' => CommercialPlan::KIND_FIXED, 'status' => CommercialPlan::STATUS_ACTIVE]);
        $product = $this->classifiedProduct('cy-fixed-audit-subscription');
        CommercialPlanProductMap::create(['commercial_plan_id' => $fixed->id, 'provider_product_id' => $product->id,
            'region_code' => 'CY', 'direction' => CommercialPlanProductMap::DIRECTION_BOTH]);
        $account = $this->account(null, 'FIXED-AUDIT');
        $account->forceFill(['commercial_plan_id' => $fixed->id])->saveQuietly();
        \DB::table('account_provider_plan_readings')->insert([
            'starlink_account_id' => $account->id, 'product_id' => $product->product_id,
            'service_line_id' => 'SL-AUDIT', 'subscription_reference_id' => 'SUB-AUDIT', 'observed_at' => now(),
        ]);
        AccountProviderDataPoolReading::forceCreate([
            'starlink_account_id' => $account->id, 'data_pool_id' => self::POOL, 'base_product_id' => $product->product_id,
            'recurring_blocks' => [['product_id' => self::B500, 'units' => 1, 'unit_bytes' => 500_000_000_000]],
            'current_blocks' => [], 'observed_at' => now(),
        ]);
        $before = $account->fresh()->getAttributes();
        $audits = \DB::table('audit_events')->count();
        foreach (['off', 'shadow', 'live'] as $mode) {
            config(['accounts.provider_fixed_plan_sync_mode' => $mode]);
            $this->assertSame(['differs', 'levant_has_no_configuration'], $this->stateOf($this->compare($account, $this->pool([self::B500 => 1]))));
            $this->assertSame(['differs', 'levant_has_no_configuration'], $this->stateOf(app(C::class)->fromReading($account)));
            $this->assertSame(0, Artisan::call('accounts:provider-plan-mismatches', ['--json' => true]));
            $rows = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR)['accounts'];
            $this->assertSame(['FIXED-AUDIT'], array_column($rows, 'account_number'));
            $this->assertSame('matches', $rows[0]['plan_state'], 'the coarse product match alone would hide this diagnostic row');
            $this->assertSame('levant_has_no_configuration', $rows[0]['data_blocks_reason']);
        }
        $this->assertSame($before, $account->fresh()->getAttributes());
        $this->assertSame($audits, \DB::table('audit_events')->count());
    }

    /** @param array<string,int> $units @return array<string,mixed> */
    private function pool(array $units): array
    {
        return [
            'data_pool_id' => self::POOL, 'base_product_id' => self::BASE, 'observed_at' => now()->toISOString(),
            'recurring' => array_map(static fn (string $id, int $n): array => ['product_id' => $id, 'units' => $n, 'unit_bytes' => null], array_keys($units), $units),
            'current_cycle' => [],
        ];
    }

    private function compare(StarlinkAccount $account, array $pool): ?array
    {
        return app(C::class)->compare($account, $pool);
    }

    private function sold(?string $number = null): StarlinkAccount
    {
        return $this->account($this->quote->id, $number);
    }

    private function account(?int $quoteId, ?string $number = null): StarlinkAccount
    {
        static $next = 1300;
        $account = StarlinkAccount::createWithNumber(['account_number' => $number ?? (string) $next++, 'type' => 'legacy']);
        $account->forceFill([
            'commercial_plan_id' => $quoteId === null ? null : $this->plan->id,
            'commercial_price_quote_id' => $quoteId,
        ])->saveQuietly();

        return $account->fresh();
    }

    /** @return array{0:?string,1:?string} */
    private function stateOf(?array $result): array
    {
        return [$result['state'] ?? null, $result['reason'] ?? null];
    }
}
