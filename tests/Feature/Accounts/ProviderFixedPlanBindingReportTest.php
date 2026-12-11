<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Models\User;
use App\Modules\Accounts\Models\AccountProviderDataPoolReading;
use App\Modules\Accounts\Models\AccountProviderPlanReading;
use App\Modules\Accounts\Models\CommercialPlan;
use App\Modules\Accounts\Models\CommercialPlanPrice;
use App\Modules\Accounts\Models\ProviderFixedPlanReadMap;
use App\Modules\Accounts\Models\ProviderSyncRun;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Models\StarlinkOperationEvent as Event;
use App\Modules\Accounts\Services\OperationEvents\ClientOperationTime;
use App\Modules\Accounts\Services\OperationEvents\StarlinkOperationEventRecorder;
use App\Modules\Accounts\Services\Plans\FixedPlanReadMapProvisioning;
use App\Modules\Accounts\Services\ProviderSync\ProviderFixedPlanBindingReport as Report;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Console\GrantExplicitPermissionCommand;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The estate-wide answer the owner reviews between `shadow` and `live`: for
 * every line a clean live sync recorded, what the reviewed catalogue names it
 * and what that would change — computed through the binding's own matcher,
 * and without writing anything.
 */
final class ProviderFixedPlanBindingReportTest extends TestCase
{
    use RefreshDatabase;

    private const UNLIMITED = 'cy-consumer-subscription-mini-mobile-regional-increased-0526';

    private const HUNDRED = 'cy-consumer-subscription-roam-100-0526';

    private const LOCAL = 'cy-consumer-local-priority-terminal-access-fee';

    private const BLOCK_50 = 'cy-consumer-local-priority-50gb-data-block';

    /** @var array<string, CommercialPlan> */
    private array $plans = [];

    /** @var array<string, CommercialPlanPrice> */
    private array $prices = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->startOfSecond());
        foreach ([
            'legacy-unlimited' => [null, true, 13000], 'legacy-100gb' => [100, false, 6500],
            'localpriority50' => [50, false, 6500], 'localpriority100' => [100, false, 9000],
            'localpriority500' => [500, false, 18000], 'globalpriority50' => [50, false, 38000],
        ] as $key => [$gb, $unlimited, $sell]) {
            $this->plans[$key] = CommercialPlan::forceCreate(['key' => $key, 'name_ar' => $key, 'data_allowance_gb' => $gb,
                'is_unlimited' => $unlimited, 'configuration_kind' => 'fixed', 'status' => 'active']);
            $this->prices[$key] = CommercialPlanPrice::query()->create(['commercial_plan_id' => $this->plans[$key]->id,
                'currency' => 'USD', 'minor_unit_exponent' => 2, 'sell_price_minor' => $sell, 'supplier_price_minor' => 100,
                'billing_cycle' => 'monthly', 'effective_from' => now()->subMonth()]);
        }
        $reviewer = User::factory()->create();
        app(PlatformPermissionService::class)->bootstrapGrant($reviewer->fresh(), PlatformPermissionService::PLANS_MANAGE, new GrantExplicitPermissionCommand);
        $provisioning = app(FixedPlanReadMapProvisioning::class);
        $provisioning->run($reviewer->fresh(), true, $provisioning->run()['digest']);
    }

    public function test_it_names_what_live_would_rebind_and_what_it_would_bill(): void
    {
        // M2903: Roam 100 GB in LEVANT, Roam Unlimited on Starlink.
        $m2903 = $this->linked('M2903', 'legacy-100gb', ['financial_value_amount' => '130.00']);
        $this->roamReading($m2903, self::UNLIMITED);
        $this->syncRun($m2903, ['state' => 'shadow', 'reason' => 'would_bind_fixed_plan', 'applied' => false]);
        $bound = $this->linked('M1', 'legacy-unlimited');
        $this->roamReading($bound, self::UNLIMITED);
        $unlinked = $this->account('M2');
        $this->roamReading($unlinked, self::HUNDRED);
        $priority = $this->linked('M3', 'localpriority50');
        $this->poolReading($priority, [[self::BLOCK_50, 2, 50_000_000_000]]);
        $unseen = $this->linked('M4', 'localpriority50');
        $this->poolReading($unseen, [[self::BLOCK_50, 3, 50_000_000_000]]);
        $alsoUnseen = $this->account('M5');
        $this->poolReading($alsoUnseen, [[self::BLOCK_50, 3, 50_000_000_000]]);
        $noPool = $this->linked('M6', 'legacy-unlimited');
        $this->planReading($noPool, self::UNLIMITED);
        $this->linked('M7', 'legacy-unlimited');
        $before = $this->tableCounts();

        $report = app(Report::class)->build();

        $this->assertSame($before, $this->tableCounts(), 'the report writes nothing');
        $byAccount = collect($report['rows'])->keyBy('account_number');
        $this->assertSame(Report::WOULD_REBIND, $byAccount['M2903']['verdict']);
        $this->assertSame(['legacy-100gb', 'legacy-unlimited', 6500, 13000], [
            $byAccount['M2903']['current_plan_key'], $byAccount['M2903']['mapped_plan_key'],
            $byAccount['M2903']['current_sell_minor'], $byAccount['M2903']['mapped_sell_minor'],
        ]);
        $this->assertSame('shadow', $byAccount['M2903']['last_binding']['state'], 'the sync\'s own decision is shown beside it');
        $this->assertSame(Report::ALREADY_BOUND, $byAccount['M1']['verdict']);
        $this->assertSame(Report::WOULD_BIND_UNLINKED, $byAccount['M2']['verdict']);
        $this->assertSame('130.00', $byAccount['M2903']['legacy_amount']);
        $this->assertSame([Report::WOULD_REBIND, 'localpriority100'], [$byAccount['M3']['verdict'], $byAccount['M3']['mapped_plan_key']]);
        $this->assertSame(Report::UNMATCHED_SIGNATURE, $byAccount['M4']['verdict'], '150 GB is never read as 3 × 50 GB of a reviewed plan');
        $this->assertSame(Report::INCOMPLETE_READING, $byAccount['M6']['verdict'], 'an unrecorded pool is not "no pool"');
        $this->assertSame(1, $report['linked_without_reading']);

        $transition = collect($report['transitions'])->firstWhere('from_plan_key', 'legacy-100gb');
        $this->assertSame(['legacy-unlimited', 1, ['M2903']], [$transition['to_plan_key'], $transition['count'], $transition['accounts']]);
        $this->assertSame(2, $report['unmatched_signatures'][0]['count']);
        $this->assertSame([['product_id' => self::BLOCK_50, 'units' => 3, 'unit_bytes' => 50_000_000_000]],
            $report['unmatched_signatures'][0]['signature']['recurring_blocks']);
    }

    public function test_a_row_the_binding_could_not_use_is_held_not_matched(): void
    {
        $account = $this->linked('M8', 'legacy-100gb');
        $this->roamReading($account, self::UNLIMITED);
        ProviderFixedPlanReadMap::query()->where('base_product_id', self::UNLIMITED)->update(['enabled' => false]);

        $row = collect(app(Report::class)->build()['rows'])->firstWhere('account_number', 'M8');
        $this->assertSame(Report::MAPPING_HELD, $row['verdict']);
        $this->assertSame('mapping_not_active', $row['resolution']['reason']);
        $this->assertNull($row['mapped_plan_id']);
    }

    public function test_readings_of_two_different_lines_describe_no_signature(): void
    {
        $account = $this->linked('M9', 'legacy-100gb');
        $this->roamReading($account, self::UNLIMITED);
        AccountProviderDataPoolReading::query()->whereKey($account->id)->update(['service_line_id' => 'ANOTHER-LINE']);

        $this->assertSame(Report::INCOMPLETE_READING, collect(app(Report::class)->build()['rows'])->firstWhere('account_number', 'M9')['verdict']);
    }

    public function test_a_pool_reading_from_an_earlier_read_is_not_paired_with_a_newer_product(): void
    {
        // A pool read failed on the latest sync, so the pool reading still
        // holds an earlier configuration beside the newer product reading.
        $account = $this->linked('M10', 'localpriority100');
        $this->poolReading($account, [[self::BLOCK_50, 2, 50_000_000_000]]);
        AccountProviderPlanReading::query()->whereKey($account->id)->update(['observed_at' => now()]);

        $this->assertSame(Report::INCOMPLETE_READING, collect(app(Report::class)->build()['rows'])->firstWhere('account_number', 'M10')['verdict']);
    }

    public function test_it_mirrors_the_bindings_own_account_side_holds(): void
    {
        $blocks = CommercialPlan::forceCreate(['key' => 'some-blocks', 'name_ar' => 'x', 'configuration_kind' => 'data_blocks', 'status' => 'active']);
        $configured = $this->account('M11', ['commercial_plan_id' => $blocks->id]);
        $this->roamReading($configured, self::UNLIMITED);
        // Linked to the mapped plan, with another plan's price frozen on it.
        $broken = $this->account('M12', ['commercial_plan_id' => $this->plans['legacy-unlimited']->id, 'commercial_plan_price_id' => $this->prices['legacy-100gb']->id]);
        $this->roamReading($broken, self::UNLIMITED);
        $control = $this->linked('M13', 'legacy-unlimited');
        $this->roamReading($control, self::UNLIMITED);

        $rows = collect(app(Report::class)->build()['rows'])->keyBy('account_number');
        $this->assertSame(Report::CONFIGURATION_OWNED, $rows['M11']['verdict'], 'a non-fixed plan is never re-bound');
        $this->assertSame(Report::BINDING_INVALID, $rows['M12']['verdict'], 'a foreign frozen price is not "already bound"');
        $this->assertSame(Report::ALREADY_BOUND, $rows['M13']['verdict']);
    }

    public function test_the_last_binding_is_the_newest_run_that_evaluated_one(): void
    {
        $account = $this->linked('M14', 'legacy-100gb');
        $this->roamReading($account, self::UNLIMITED);
        $this->syncRun($account, ['state' => 'shadow', 'reason' => 'would_bind_fixed_plan', 'applied' => false]);
        // Newer runs that evaluated nothing: the mode briefly off, and none at all.
        $this->syncRun($account, ['state' => 'disabled', 'reason' => 'fixed_plan_sync_disabled', 'applied' => false]);
        (new ProviderSyncRun)->forceFill(['client_operation_id' => (string) Str::uuid(), 'snapshot_digest' => str_repeat('b', 64),
            'mode' => 'live', 'status' => ProviderSyncRun::STATUS_COMPLETED, 'outcome' => 'exact_match',
            'starlink_account_id' => $account->id, 'started_at' => now(), 'completed_at' => now(), 'result' => ['success' => true]])->save();

        $binding = collect(app(Report::class)->build()['rows'])->firstWhere('account_number', 'M14')['last_binding'];
        $this->assertSame(['shadow', 'would_bind_fixed_plan', 'live'], [$binding['state'], $binding['reason'], $binding['sync_mode']]);
    }

    public function test_a_line_mid_change_is_pending_or_for_review_never_a_rebind(): void
    {
        $ends = now()->addWeeks(3)->toISOString();
        $recurring50 = ['product_id' => self::BLOCK_50, 'count' => 1, 'bytes' => 50_000_000_000, 'type' => 'RecurringPerBillingCycle', 'expires_at' => $ends];
        $oneTime50 = ['product_id' => self::BLOCK_50, 'count' => 1, 'bytes' => 50_000_000_000, 'type' => 'OneTimePurchase', 'expires_at' => $ends];
        // Observed 2026-11-10: «add to current cycle» 50 → 100 GB.
        $observed = $this->linked('M20', 'localpriority50');
        $this->poolReading($observed, [[self::BLOCK_50, 2, 50_000_000_000], ['cy-consumer-local-priority-500gb-data-block', 0, 500_000_000_000]], [$recurring50, $oneTime50]);
        // Next cycle only: two reserved, one renewing, nothing bought.
        $scheduled = $this->linked('M21', 'localpriority50');
        $this->poolReading($scheduled, [[self::BLOCK_50, 2, 50_000_000_000]], [$recurring50]);
        // A top-up only: reserved unchanged.
        $topUp = $this->linked('M22', 'localpriority50');
        $this->poolReading($topUp, [[self::BLOCK_50, 1, 50_000_000_000]], [$recurring50, $oneTime50]);
        // A block whose type nobody reported.
        $untyped = $this->linked('M23', 'localpriority50');
        $this->poolReading($untyped, [[self::BLOCK_50, 1, 50_000_000_000]], [['product_id' => self::BLOCK_50, 'count' => 1, 'bytes' => 50_000_000_000, 'expires_at' => $ends]]);

        // Changing TO a configuration no reviewed row names (3 × 50 GB).
        $toUnseen = $this->linked('M24', 'localpriority50');
        $this->poolReading($toUnseen, [[self::BLOCK_50, 3, 50_000_000_000]], [$recurring50]);

        $report = app(Report::class)->build();
        $rows = collect($report['rows'])->keyBy('account_number');
        $this->assertSame([Report::PENDING_NEXT_CYCLE, null], [$rows['M24']['verdict'], $rows['M24']['pending_plan_key']]);
        $this->assertSame([['product_id' => self::BLOCK_50, 'units' => 3, 'unit_bytes' => 50_000_000_000]],
            collect($report['unmatched_signatures'])->firstWhere('example_account', 'M24')['signature']['recurring_blocks'] ?? null,
            'a gap a line is changing to is listed before the renewal it waits for');
        $this->assertNull($rows['M23']['pending_plan_key'], 'an unknown cycle names no pending plan');
        $this->assertSame([Report::CHANGE_NEEDS_REVIEW, 'localpriority100', null], [$rows['M20']['verdict'], $rows['M20']['pending_plan_key'], $rows['M20']['mapped_plan_key']]);
        $this->assertSame([Report::PENDING_NEXT_CYCLE, 'localpriority100'], [$rows['M21']['verdict'], $rows['M21']['pending_plan_key']]);
        $this->assertSame(Report::ALREADY_BOUND, $rows['M22']['verdict'], 'a top-up beside an unchanged reservation changes no plan');
        $this->assertSame([Report::INCOMPLETE_READING, 'current_cycle_block_type_unknown'], [$rows['M23']['verdict'], $rows['M23']['resolution']['reason']]);
        $this->assertSame([], array_values(array_filter($report['transitions'], fn (array $t): bool => array_intersect(['M20', 'M21'], $t['accounts']) !== [])),
            'no money effect is claimed for a line mid-change');
    }

    public function test_a_current_cycle_upgrade_the_recorded_operation_proves_is_a_rebind_not_a_review(): void
    {
        $ends = now()->addWeeks(3)->toISOString();
        $bought = now()->subHours(2);
        $recurring50 = ['product_id' => self::BLOCK_50, 'count' => 1, 'bytes' => 50_000_000_000, 'type' => 'RecurringPerBillingCycle', 'starts_at' => now()->subWeek()->toISOString(), 'expires_at' => $ends];
        $oneTime50 = ['product_id' => self::BLOCK_50, 'count' => 1, 'bytes' => 50_000_000_000, 'type' => 'OneTimePurchase', 'starts_at' => $bought->toISOString(), 'expires_at' => $ends];
        $target = [[self::BLOCK_50, 2, 50_000_000_000], ['cy-consumer-local-priority-500gb-data-block', 0, 500_000_000_000]];
        $proven = $this->linked('M30', 'localpriority50');
        $this->poolReading($proven, $target, [$recurring50, $oneTime50]);
        $unproven = $this->linked('M31', 'localpriority50');
        $this->poolReading($unproven, $target, [$recurring50, $oneTime50]);
        // The employee's «add to current cycle», as the page observer records it — for M30 alone.
        app(StarlinkOperationEventRecorder::class)->record((string) Str::uuid(), Event::OP_DATA_BLOCK_CHANGE, Event::SOURCE_STARLINK_UI, Event::RESULT_SUCCESS,
            account: $proven, performedBy: User::factory()->create(), identifiers: ['service_line_id' => 'SL-'.$proven->id],
            details: ['http_status' => 200, 'change_path' => Event::CHANGE_PATH_RECURRING_DATA, 'apply_to_current_month' => true,
                'data_blocks' => [['product_id' => self::BLOCK_50, 'count' => 2], ['product_id' => 'cy-consumer-local-priority-500gb-data-block', 'count' => 0]]],
            clientTime: ClientOperationTime::assess($bought->subSecond()->toISOString(), now()->toISOString(), CarbonImmutable::now()));

        $rows = collect(app(Report::class)->build()['rows'])->keyBy('account_number');
        // The binding's own rule: proven, it would bind the new plan now; the
        // same read without the operation stays a person's review.
        $this->assertSame([Report::WOULD_REBIND, 'localpriority100'], [$rows['M30']['verdict'], $rows['M30']['mapped_plan_key']]);
        $this->assertSame(Report::CHANGE_NEEDS_REVIEW, $rows['M31']['verdict']);
    }

    public function test_the_command_prints_the_review_without_writing(): void
    {
        $account = $this->linked('M2903', 'legacy-100gb');
        $this->roamReading($account, self::UNLIMITED);
        $before = $this->tableCounts();

        $this->artisan('accounts:fixed-plan-binding-report')
            ->expectsOutputToContain('would_rebind: 1')
            ->expectsOutputToContain('Read-only')
            ->assertSuccessful();
        $this->assertSame($before, $this->tableCounts());
    }

    private function account(string $number, array $attributes = []): StarlinkAccount
    {
        $account = StarlinkAccount::createWithNumber(['account_number' => $number, 'type' => 'legacy']);
        $account->forceFill($attributes)->saveQuietly();

        return $account->fresh();
    }

    private function linked(string $number, string $planKey, array $attributes = []): StarlinkAccount
    {
        return $this->account($number, $attributes + ['commercial_plan_id' => $this->plans[$planKey]->id, 'commercial_plan_price_id' => $this->prices[$planKey]->id]);
    }

    private function planReading(StarlinkAccount $account, string $productId): void
    {
        (new AccountProviderPlanReading)->forceFill(['starlink_account_id' => $account->id, 'product_id' => $productId,
            'service_line_id' => 'SL-'.$account->id, 'subscription_reference_id' => 'SUB-'.$account->id, 'observed_at' => now()->subHour()])->save();
    }

    private function roamReading(StarlinkAccount $account, string $productId): void
    {
        $this->planReading($account, $productId);
        (new AccountProviderDataPoolReading)->forceFill(['starlink_account_id' => $account->id, 'service_line_id' => 'SL-'.$account->id,
            'subscription_reference_id' => 'SUB-'.$account->id, 'data_pool_id' => null, 'observed_at' => now()->subHour()])->save();
    }

    /**
     * A recorded Priority read. Without `$current` this cycle renews exactly
     * the reserved blocks — the steady state.
     *
     * @param  list<array{0:string,1:int,2:int}>  $blocks
     * @param  list<array<string,mixed>>|null  $current
     */
    private function poolReading(StarlinkAccount $account, array $blocks, ?array $current = null): void
    {
        $this->planReading($account, self::LOCAL);
        (new AccountProviderDataPoolReading)->forceFill(['starlink_account_id' => $account->id, 'service_line_id' => 'SL-'.$account->id,
            'subscription_reference_id' => 'SUB-'.$account->id, 'data_pool_id' => 'DP-'.$account->id, 'base_product_id' => self::LOCAL,
            'data_product_type' => 'Land', 'observed_at' => now()->subHour(),
            'recurring_blocks' => array_map(fn (array $b): array => ['product_id' => $b[0], 'units' => $b[1], 'unit_bytes' => $b[2]], $blocks),
            'current_blocks' => $current ?? array_values(array_map(fn (array $b): array => ['product_id' => $b[0], 'count' => $b[1], 'bytes' => $b[1] * $b[2], 'type' => 'RecurringPerBillingCycle', 'expires_at' => now()->addWeeks(3)->toISOString()],
                array_filter($blocks, fn (array $b): bool => $b[1] > 0))),
        ])->save();
    }

    private function syncRun(StarlinkAccount $account, array $binding): void
    {
        (new ProviderSyncRun)->forceFill(['client_operation_id' => (string) Str::uuid(), 'snapshot_digest' => str_repeat('a', 64),
            'mode' => 'live', 'status' => ProviderSyncRun::STATUS_COMPLETED, 'outcome' => 'exact_match',
            'starlink_account_id' => $account->id, 'started_at' => now(), 'completed_at' => now(),
            'result' => ['success' => true, 'fixed_plan_binding' => $binding]])->save();
    }

    /** @return array<string,int> */
    private function tableCounts(): array
    {
        return collect(['starlink_accounts', 'provider_fixed_plan_read_maps', 'audit_events', 'provider_sync_runs', 'account_provider_plan_readings'])
            ->mapWithKeys(fn (string $table): array => [$table => DB::table($table)->count()])
            ->merge(['bound' => StarlinkAccount::query()->whereNotNull('commercial_plan_id')->count()])
            ->all();
    }
}
