<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Models\User;
use App\Modules\Accounts\Models\CommercialPlan;
use App\Modules\Accounts\Models\CommercialPlanPrice;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Models\StarlinkOperationEvent as Event;
use App\Modules\Accounts\Services\OperationEvents\ClientOperationTime;
use App\Modules\Accounts\Services\OperationEvents\StarlinkOperationEventRecorder;
use App\Modules\Accounts\Services\Plans\FixedPlanReadMapProvisioning;
use App\Modules\Accounts\Services\Plans\FixedPlanReadSignatureManifest as Manifest;
use App\Modules\Accounts\Services\ProviderSync\ProviderSnapshot;
use App\Modules\Accounts\ValueObjects\ProviderDataBlockCycle as Cycle;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Console\GrantExplicitPermissionCommand;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\SyncsProviderSnapshots;
use Tests\TestCase;

/**
 * Every Priority size the catalogue sells, against what «مزامنة LEVANT» binds
 * (2026-11-11): each configuration seen or forced by Starlink's own blocks
 * binds its plan and that plan's price, through the provisioned maps and the
 * real sync — and a size two combinations reach binds nothing until a person
 * decides. One-off top-ups and changes reserved for the next cycle keep the
 * same rules at every size.
 */
final class PriorityReadMapSizesTest extends TestCase
{
    use RefreshDatabase;
    use SyncsProviderSnapshots;

    private const LINE = 'SL-623000-80';

    private const FAMILY = [
        'Land' => ['cy-consumer-local-priority-terminal-access-fee', 'cy-consumer-local-priority-50gb-data-block', 'cy-consumer-local-priority-500gb-data-block'],
        'Ocean' => ['cy-consumer-global-priority-terminal-access-fee', 'cy-consumer-global-priority-50gb-data-block', 'cy-consumer-global-priority-500gb-data-block'],
    ];

    private User $actor;

    private StarlinkAccount $target;

    /** @var array<string, CommercialPlanPrice> */
    private array $prices = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-11-11T10:00:00Z'));
        config(['accounts.dynamic_plans_enabled' => false, 'accounts.provider_fixed_plan_sync_mode' => 'live']);
        Http::preventStrayRequests();
        $this->bindFakeSyncAccess();
        $this->actor = User::factory()->admin()->create();
        app(PlatformPermissionService::class)->bootstrapGrant($this->actor->fresh(), PlatformPermissionService::PLANS_MANAGE, new GrantExplicitPermissionCommand);
        // Every plan the catalogue sells — the ones under review too, so a
        // size left unbound is the review working, not a plan missing.
        $shapes = [];
        foreach (Manifest::entries() as $entry) {
            $shapes[$entry['plan']['key']] = [$entry['plan']['data_allowance_gb'], $entry['plan']['is_unlimited']];
        }
        foreach (Manifest::unconfirmed() as $plan) {
            $shapes[$plan['plan_key']] ??= [$plan['data_allowance_gb'], false];
        }
        foreach ($shapes as $key => [$gb, $unlimited]) {
            $plan = CommercialPlan::forceCreate(['key' => $key, 'name_ar' => $key, 'data_allowance_gb' => $gb, 'is_unlimited' => $unlimited,
                'configuration_kind' => 'fixed', 'status' => 'active']);
            $this->prices[$key] = CommercialPlanPrice::query()->create(['commercial_plan_id' => $plan->id, 'currency' => 'USD',
                'minor_unit_exponent' => 2, 'sell_price_minor' => 1000 + ($gb ?? 900) * 10, 'supplier_price_minor' => 100,
                'billing_cycle' => 'monthly', 'effective_from' => now()->subMonth()]);
        }
        $provisioning = app(FixedPlanReadMapProvisioning::class);
        $review = $provisioning->run();
        $this->assertSame([FixedPlanReadMapProvisioning::READY => count(Manifest::entries())], $review['counts']);
        $provisioning->run($this->actor->fresh(), true, $review['digest']);
        $this->target = $this->account('1300', [
            'serial_number' => self::SERIAL, 'kit_number' => self::KIT, 'ut_number' => self::UT, 'acc_number' => self::ACC,
            'service_status' => 'فعال', 'financial_value_amount' => '65.00', 'account_name' => 'CUSTOMER NAME',
        ]);
        $this->travel(1)->minutes();
    }

    public function test_every_seen_or_forced_priority_configuration_binds_its_plan_and_that_plans_price(): void
    {
        $priority = array_values(array_filter(Manifest::entries(), static fn (array $e): bool => $e['signature']['family'] !== Manifest::FAMILY_SUBSCRIPTION));
        $this->assertCount(36, $priority, '4 seen + 15 forced + 17 owner-policy configurations');
        foreach ($priority as $entry) {
            $key = $entry['plan']['key'];
            $this->link($key === 'localpriority50' ? 'localpriority100' : 'localpriority50');
            $units = $this->units($entry['signature']['recurring_blocks']);

            $result = $this->sync($this->actor, $this->read($entry['signature']['family'], $units, $units));

            $this->assertSame(['applied', true], [$result->fixedPlanBinding['state'], $result->fixedPlanBinding['applied']], $key);
            $this->assertBoundTo($key, $key);
            $this->travel(1)->minutes();
        }
    }

    public function test_a_size_two_combinations_reach_binds_nothing_until_a_person_decides(): void
    {
        foreach ([
            '1 TB mixed blocks' => ['Land', [500 => 1, 50 => 10]],
            '1 TB as twenty 50 GB blocks' => ['Land', [50 => 20]],
            '500 GB as ten 50 GB blocks' => ['Land', [50 => 10]],
            'Global 500 GB as ten small blocks' => ['Ocean', [50 => 10]],
            '550 GB has no published tier' => ['Land', [500 => 1, 50 => 1]],
            'Global 550 GB has no published tier' => ['Ocean', [500 => 1, 50 => 1]],
        ] as $case => [$family, $units]) {
            $this->link('localpriority50');

            $result = $this->sync($this->actor, $this->read($family, $units, $units));

            $this->assertFalse($result->fixedPlanBinding['applied'], $case);
            $this->assertSame('unmatched', $result->fixedPlanBinding['state'], $case.': valid unapproved evidence is not invalid');
            $this->assertBoundTo('localpriority50', $case);
            $this->travel(1)->minutes();
        }
        // ...and each of them is on the review list, by its plan.
        $review = collect(Manifest::unconfirmed())->keyBy('plan_key');
        $this->assertNotContains('2 × '.self::FAMILY['Land'][2], $review['localpriority1tb']['configurations']);
        $this->assertContains('20 × '.self::FAMILY['Land'][1], $review['localpriority1tb']['configurations']);
        $this->assertSame(['10 × '.self::FAMILY['Land'][1]], $review['localpriority500']['configurations']);
        $this->assertSame(['10 × '.self::FAMILY['Ocean'][1]], $review['globalpriority500']['configurations']);
    }

    public function test_a_one_off_top_up_beside_an_unchanged_reservation_changes_no_plan_at_any_size(): void
    {
        foreach ([['Land', 'localpriority200', [50 => 4]], ['Ocean', 'globalpriority300', [50 => 6]], ['Land', 'localpriority500', [500 => 1]]] as [$family, $key, $units]) {
            $this->link('localpriority50');

            $result = $this->sync($this->actor, $this->read($family, $units, $units, [[1, now()->subDay()->toISOString()]]));

            $this->assertTrue($result->fixedPlanBinding['applied'], $key);
            $this->assertBoundTo($key, $key.': the top-up moved the plan');
            $this->travel(1)->minutes();
        }
    }

    public function test_a_change_reserved_for_the_next_cycle_is_not_applied_before_it_then_binds_the_new_size(): void
    {
        $this->link('localpriority200');
        $held = $this->sync($this->actor, $this->read('Land', [50 => 5], [50 => 4]));
        $this->assertSame(['held', Cycle::PENDING, false], [$held->fixedPlanBinding['state'], $held->fixedPlanBinding['reason'], $held->fixedPlanBinding['applied']]);
        $this->assertBoundTo('localpriority200', 'applied before its cycle');

        $this->travelTo(CarbonImmutable::parse('2026-12-06T09:00:00Z'));
        $renewed = $this->sync($this->actor, $this->read('Land', [50 => 5], [50 => 5], [], '2026-12-05T00:00:03Z', '2027-01-05T00:00:00Z'));
        $this->assertTrue($renewed->fixedPlanBinding['applied'], json_encode($renewed->fixedPlanBinding));
        $this->assertBoundTo('localpriority250');
    }

    public function test_an_add_to_current_upgrade_between_forced_sizes_binds_now_when_its_operation_proves_it(): void
    {
        $this->link('localpriority150');
        $this->operate(now()->subMinutes(3), [50 => 4]);
        $upgrade = $this->read('Land', [50 => 4], [50 => 3], [[1, now()->subMinutes(3)->addSeconds(2)->toISOString()]]);

        $result = $this->sync($this->actor, $upgrade);

        $this->assertSame(['applied', 'current_cycle_upgrade_proven'], [$result->fixedPlanBinding['state'], $result->fixedPlanBinding['reason']]);
        $this->assertBoundTo('localpriority200');

        // The same read with no recorded operation is held for a person.
        $this->travel(1)->minutes();
        Event::query()->delete();
        $this->link('localpriority150');
        $held = $this->sync($this->actor, $this->read('Land', [50 => 4], [50 => 3], [[1, now()->subMinutes(4)->toISOString()]]));
        $this->assertSame(['held', Cycle::UNCONFIRMED], [$held->fixedPlanBinding['state'], $held->fixedPlanBinding['reason']]);
        $this->assertBoundTo('localpriority150');
    }

    public function test_new_local_policy_waits_for_renewal_and_ignores_one_off_topups(): void
    {
        $this->assertPolicyCycle('Land', 'localpriority');
    }

    public function test_new_global_policy_waits_for_renewal_and_ignores_one_off_topups(): void
    {
        $this->assertPolicyCycle('Ocean', 'globalpriority');
    }

    private function assertPolicyCycle(string $family, string $prefix): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-11T11:00:00Z'));
        $base = $prefix.'500';
        $target = $family === 'Land' ? 'localpriority1tb' : 'globalpriority1000';
        $this->link($base);
        $held = $this->sync($this->actor, $this->read($family, [500 => 2], [500 => 1]));
        $this->assertSame(['held', Cycle::PENDING, false], [$held->fixedPlanBinding['state'], $held->fixedPlanBinding['reason'], $held->fixedPlanBinding['applied']]);
        $this->assertBoundTo($base);

        $this->travelTo(CarbonImmutable::parse('2026-12-06T09:00:00Z'));
        $renewed = $this->sync($this->actor, $this->read($family, [500 => 2], [500 => 2], [], '2026-12-05T00:00:03Z', '2027-01-05T00:00:00Z'));
        $this->assertTrue($renewed->fixedPlanBinding['applied'], json_encode($renewed->fixedPlanBinding));
        $this->assertBoundTo($target);

        $this->travel(1)->minutes();
        $topup = $this->sync($this->actor, $this->read($family, [500 => 2], [500 => 2], [[1, now()->subMinute()->toISOString()]], '2026-12-05T00:00:03Z', '2027-01-05T00:00:00Z'));
        $this->assertSame('unchanged', $topup->fixedPlanBinding['state']);
        $this->assertBoundTo($target);
    }

    private function assertBoundTo(string $planKey, string $message = ''): void
    {
        $account = $this->target->fresh();
        $this->assertSame('65.00', $account->financial_value_amount, 'read binding never rewrites historical financial value');
        $this->assertSame([$this->prices[$planKey]->commercial_plan_id, $this->prices[$planKey]->id],
            [$account->commercial_plan_id, $account->commercial_plan_price_id], $message ?: $planKey);
    }

    private function link(string $planKey): void
    {
        $this->target->refresh()->forceFill(['commercial_plan_id' => $this->prices[$planKey]->commercial_plan_id,
            'commercial_plan_price_id' => $this->prices[$planKey]->id, 'updated_at' => now()->subMinutes(30)])->saveQuietly();
    }

    /** @param  array<int,int>  $units  block size in GB => units */
    private function operate(CarbonInterface $at, array $units): void
    {
        $at = CarbonImmutable::instance($at);
        app(StarlinkOperationEventRecorder::class)->record(
            (string) Str::uuid(), Event::OP_DATA_BLOCK_CHANGE, Event::SOURCE_STARLINK_UI, Event::RESULT_SUCCESS,
            account: $this->target, performedBy: $this->actor, identifiers: ['service_line_id' => self::LINE], extensionVersion: '0.21.0',
            details: ['http_status' => 200, 'change_path' => Event::CHANGE_PATH_RECURRING_DATA, 'apply_to_current_month' => true,
                'data_blocks' => array_map(fn (int $size, int $n): array => ['product_id' => $this->blockId('Land', $size), 'count' => $n], array_keys($units), $units)],
            clientTime: ClientOperationTime::assess($at->toISOString(), now()->toISOString(), CarbonImmutable::now()),
        );
    }

    /**
     * A line on `$family`'s Priority base: `$reserved` renews from the next
     * cycle, `$renewing` renews this cycle, and 50 GB one-offs `[count, start]`.
     *
     * @param  array<int,int>  $reserved
     * @param  array<int,int>  $renewing
     * @param  list<array{0:int,1:string}>  $oneOffs
     */
    private function read(string $family, array $reserved, array $renewing, array $oneOffs = [], string $starts = '2026-11-05T00:00:03Z', string $expires = '2026-12-05T00:00:00Z'): ProviderSnapshot
    {
        $current = [];
        foreach ($renewing as $size => $n) {
            $current[] = ['product_id' => $this->blockId($family, $size), 'count' => $n, 'bytes' => $n * $size * 1_000_000_000,
                'type' => Cycle::TYPE_RECURRING, 'starts_at' => $starts, 'expires_at' => $expires];
        }
        foreach ($oneOffs as [$n, $at]) {
            $current[] = ['product_id' => $this->blockId($family, 50), 'count' => $n, 'bytes' => $n * 50_000_000_000,
                'type' => Cycle::TYPE_ONE_TIME, 'starts_at' => $at, 'expires_at' => $expires];
        }
        $base = self::FAMILY[$family][0];
        $payload = $this->payload(['extension_version' => '0.21.0', 'observed_at' => now()->subSeconds(10)->toISOString(), 'data_pool' => [
            'data_pool_id' => 'DP-1', 'base_product_id' => $base, 'data_product_type' => $family, 'usage_limit_bytes' => null, 'automatic_top_up' => false,
            'recurring' => array_map(fn (int $size, int $n): array => ['product_id' => $this->blockId($family, $size), 'units' => $n, 'unit_bytes' => $size * 1_000_000_000],
                array_keys($reserved), $reserved),
            'current_cycle' => $current,
        ]]);
        $payload['service_line']['subscription'] = [
            'product_id' => $base, 'product_description' => 'Plan', 'active' => true, 'is_suspended' => false, 'is_paused' => false,
            'subscription_reference_id' => 'SUB-1234', 'is_standby' => false, 'is_standby_pending' => false,
            'delayed_product_id' => null, 'delayed_data_pool_id' => null, 'data_pool_id' => 'DP-1', 'consume_from_pool' => true,
        ];

        return ProviderSnapshot::fromValidated($payload);
    }

    /** @param  list<array{product_id: string, units: int, unit_bytes: int}>  $blocks @return array<int,int> */
    private function units(array $blocks): array
    {
        $units = [];
        foreach ($blocks as $block) {
            $units[intdiv($block['unit_bytes'], 1_000_000_000)] = $block['units'];
        }

        return $units;
    }

    private function blockId(string $family, int $size): string
    {
        return self::FAMILY[$family][$size === 50 ? 1 : 2];
    }
}
