<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Models\User;
use App\Modules\Accounts\Models\CommercialPlan;
use App\Modules\Accounts\Models\CommercialPlanPrice;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\Plans\FixedPlanReadMapProvisioning;
use App\Modules\Accounts\Services\ProviderSync\ProviderFixedPlanBinding;
use App\Modules\Accounts\Services\ProviderSync\ProviderFixedPlanResolver;
use App\Modules\Accounts\Services\ProviderSync\ProviderSnapshot;
use App\Modules\Accounts\ValueObjects\ProviderDataBlockCycle as Cycle;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Console\GrantExplicitPermissionCommand;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * A Priority line's commercial binding against what its CURRENT cycle shows
 * (observed 2026-11-10): «add to current cycle» 50 → 100 GB left one 50 GB
 * block `RecurringPerBillingCycle` and one of the SAME id `OneTimePurchase`,
 * reserved two for the next cycle and read `usageLimit` 100 GB.
 *
 * The rule: the reserved configuration is the line's plan only once this
 * cycle renews it too. A scheduled change alone is never applied early, and
 * equal capacity is never taken as proof of an upgrade — it is held for a
 * person. Fixed (Roam) lines and frozen prices are untouched by any of it.
 */
final class ProviderFixedPlanCycleTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = 'cy-consumer-local-priority-terminal-access-fee';

    private const B50 = 'cy-consumer-local-priority-50gb-data-block';

    private const B500 = 'cy-consumer-local-priority-500gb-data-block';

    private User $actor;

    /** @var array<string, CommercialPlanPrice> */
    private array $prices = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->startOfSecond());
        config(['accounts.provider_fixed_plan_sync_mode' => 'live']);
        $this->actor = User::factory()->create();
        app(PlatformPermissionService::class)->bootstrapGrant($this->actor->fresh(), PlatformPermissionService::PLANS_MANAGE, new GrantExplicitPermissionCommand);
        foreach (['legacy-unlimited' => [null, true, 13000], 'legacy-100gb' => [100, false, 6500], 'localpriority50' => [50, false, 6500],
            'localpriority100' => [100, false, 9000], 'localpriority500' => [500, false, 18000], 'globalpriority50' => [50, false, 38000]] as $key => [$gb, $unlimited, $sell]) {
            $plan = CommercialPlan::forceCreate(['key' => $key, 'name_ar' => $key, 'data_allowance_gb' => $gb, 'is_unlimited' => $unlimited,
                'configuration_kind' => 'fixed', 'status' => 'active']);
            $this->prices[$key] = CommercialPlanPrice::query()->create(['commercial_plan_id' => $plan->id, 'currency' => 'USD',
                'minor_unit_exponent' => 2, 'sell_price_minor' => $sell, 'supplier_price_minor' => 100, 'billing_cycle' => 'monthly',
                'effective_from' => now()->subMonth()]);
        }
        $provisioning = app(FixedPlanReadMapProvisioning::class);
        $provisioning->run($this->actor->fresh(), true, $provisioning->run()['digest']);
        $this->travel(10)->seconds();
    }

    public function test_the_observed_add_to_current_cycle_is_held_for_review_and_binds_nothing(): void
    {
        $account = $this->account('localpriority50');
        $read = $this->priority(
            [[self::B50, 2], [self::B500, 0]],
            [$this->block(self::B50, 1, Cycle::TYPE_RECURRING), $this->block(self::B50, 1, Cycle::TYPE_ONE_TIME, '2026-11-11')],
            usageLimit: 100_000_000_000,
        );

        $this->assertSame(['held', Cycle::UNCONFIRMED], $this->stateOf($read));
        // The panel's fixed-plan match asks the same resolve(), so it reads
        // held with this reason and claims no comparison either way.
        $this->assertBindsNothing($account, $read, Cycle::UNCONFIRMED);
    }

    public function test_a_change_reserved_for_the_next_cycle_alone_is_never_applied_early(): void
    {
        $account = $this->account('localpriority50');
        $read = $this->priority([[self::B50, 2]], [$this->block(self::B50, 1, Cycle::TYPE_RECURRING)]);

        $this->assertSame(['held', Cycle::PENDING], $this->stateOf($read));
        $this->assertBindsNothing($account, $read, Cycle::PENDING);
    }

    public function test_a_one_off_purchase_beside_an_unchanged_reservation_is_a_top_up_and_changes_no_plan(): void
    {
        $read = $this->priority([[self::B50, 1]], [$this->block(self::B50, 1, Cycle::TYPE_RECURRING), $this->block(self::B50, 1, Cycle::TYPE_ONE_TIME)]);

        $match = $this->resolve($read);
        $this->assertSame(['matched', $this->planId('localpriority50')], [$match['state'], $match['plan_id']]);
        $account = $this->account('localpriority50');
        $result = $this->apply($account, $read);
        $this->assertSame(['unchanged', false], [$result['state'], $result['applied'] ?? false], 'the 50 GB plan stays; the top-up is not a 100 GB plan');
        $this->assertSame($this->prices['localpriority50']->id, $account->fresh()->commercial_plan_price_id);
    }

    public function test_once_the_new_cycle_renews_the_reservation_the_change_is_confirmed_and_bound(): void
    {
        $account = $this->account('localpriority50');
        $read = $this->priority([[self::B50, 2], [self::B500, 0]], [$this->block(self::B50, 2, Cycle::TYPE_RECURRING, '2026-12-05')]);

        $this->assertSame('matched', $this->resolve($read)['state']);
        $result = $this->apply($account, $read);
        $this->assertTrue($result['applied']);
        $this->assertSame([$this->planId('localpriority100'), $this->prices['localpriority100']->id],
            [$account->fresh()->commercial_plan_id, $account->fresh()->commercial_plan_price_id]);
        $this->assertDatabaseHas('audit_events', ['action' => 'account.fixed_plan_bound_from_provider_read']);
    }

    public function test_an_incomplete_current_cycle_decides_nothing(): void
    {
        $reserved = [[self::B50, 1]];
        $ends = now()->addWeeks(3)->toISOString();
        foreach ([
            'a block with no type' => [[self::B50, 1, null, $ends], Cycle::TYPE_UNKNOWN],
            'a type nobody has seen' => [[self::B50, 1, 'Promotional', $ends], Cycle::TYPE_UNKNOWN],
            'a malformed count' => [[self::B50, -1, Cycle::TYPE_RECURRING, $ends], Cycle::UNREADABLE],
            'a block with no expiry' => [[self::B50, 1, Cycle::TYPE_RECURRING, null], Cycle::UNDATED],
            'an expiry nobody can read' => [[self::B50, 1, Cycle::TYPE_RECURRING, 'soon'], Cycle::UNDATED],
        ] as $case => [[$product, $count, $type, $expires], $reason]) {
            $read = $this->priority($reserved, [['product_id' => $product, 'count' => $count, 'bytes' => 50_000_000_000]
                + ($type === null ? [] : ['type' => $type]) + ($expires === null ? [] : ['expires_at' => $expires])]);
            $this->assertSame(['unknown', $reason], $this->stateOf($read), $case);
        }
        // Nothing renews this cycle (a paused or suspended line): no change is
        // claimed in either direction — unknown, never "pending".
        $this->assertSame(['unknown', Cycle::EMPTY], $this->stateOf($this->priority($reserved, [])));
        // A previous cycle's block Starlink left unarchived is no part of this one.
        $stale = $this->block(self::B50, 1, Cycle::TYPE_RECURRING);
        $stale['expires_at'] = now()->subMonth()->toISOString();
        $this->assertSame('matched', $this->resolve($this->priority($reserved, [$stale, $this->block(self::B50, 1, Cycle::TYPE_RECURRING, expires: now()->addWeeks(3)->toISOString())]))['state'],
            'an expired block must not double what renews');
        // An unreadable pool never reaches the cycle at all.
        $unread = $this->priority($reserved, [$this->block(self::B50, 1, Cycle::TYPE_RECURRING)]);
        $unread['data_pool'] = ['data_pool_id' => 'DP-1', 'read_error' => 'http_503'];
        $this->assertSame(['unknown', 'incomplete_signature'], $this->stateOf($unread));
    }

    public function test_older_extensions_never_bind_whatever_their_read_shows(): void
    {
        foreach (['0.19.0', '0.16.0', null] as $version) {
            $read = $this->priority([[self::B50, 2]], [$this->block(self::B50, 2, Cycle::TYPE_RECURRING)]);
            $read['extension_version'] = $version;
            $this->assertSame(['held', 'extension_evidence_too_old'], $this->stateOf($read), (string) $version);
        }
    }

    public function test_a_roam_line_with_no_pool_is_untouched_by_the_cycle_rule(): void
    {
        $read = $this->payload('cy-consumer-subscription-mini-mobile-regional-increased-0526', null, false, null);
        $match = $this->resolve($read);
        $this->assertSame(['matched', $this->planId('legacy-unlimited')], [$match['state'], $match['plan_id']]);
    }

    public function test_the_cycle_rule_reads_types_never_sizes(): void
    {
        // Same product, same bytes, different types: one renews, one does not.
        $cycle = Cycle::fromCurrentCycle([$this->block(self::B50, 1, Cycle::TYPE_RECURRING), $this->block(self::B50, 1, Cycle::TYPE_ONE_TIME)], now());
        $this->assertSame([self::B50 => 1], $cycle->recurring);
        $this->assertSame([self::B50 => 1], $cycle->oneTime);
        $this->assertNull($cycle->refusalAgainst([['product_id' => self::B50, 'units' => 1]]));
        $this->assertSame(['held', Cycle::UNCONFIRMED], $cycle->refusalAgainst([['product_id' => self::B50, 'units' => 2]]),
            'recurring + one-off equal to the reservation is not proof of an upgrade');
        $this->assertSame(['unknown', Cycle::UNREADABLE], Cycle::fromCurrentCycle(null, now())->refusalAgainst([]));
        $this->assertSame(['unknown', Cycle::UNREADABLE], Cycle::fromCurrentCycle(['product_id' => self::B50], now())->refusalAgainst([]));
    }

    public function test_the_cycle_is_judged_at_the_reads_own_time_and_needs_one(): void
    {
        $reserved = [self::B50 => 1];
        $now = $this->block(self::B50, 1, Cycle::TYPE_RECURRING, expires: now()->addWeeks(3)->toISOString());
        $previous = $this->block(self::B50, 1, Cycle::TYPE_RECURRING, expires: now()->subWeek()->toISOString());
        // Healthy: one current recurring block, the read's time given.
        $this->assertNull(Cycle::fromCurrentCycle([$now], now())->refusalAgainstUnits($reserved));
        // An expired block left beside it is no part of this cycle.
        $this->assertNull(Cycle::fromCurrentCycle([$previous, $now], now())->refusalAgainstUnits($reserved), 'an expired block doubled what renews');
        // Only an expired block: nothing renews now — unknown, never "steady" or "pending".
        $this->assertSame(['unknown', Cycle::EMPTY], Cycle::fromCurrentCycle([$previous], now())->refusalAgainstUnits($reserved));
        // A block expiring exactly at the read is over.
        $edge = $this->block(self::B50, 1, Cycle::TYPE_RECURRING, expires: now()->toISOString());
        $this->assertSame(['unknown', Cycle::EMPTY], Cycle::fromCurrentCycle([$edge], now())->refusalAgainstUnits($reserved));
        // With no read time nothing is judged — not even an otherwise healthy cycle.
        $this->assertSame(['unknown', Cycle::TIME_UNKNOWN], Cycle::fromCurrentCycle([$now], null)->refusalAgainstUnits($reserved));
        // The same block judged at a later read has expired: the time is the READ's, never "now".
        $this->assertSame(['unknown', Cycle::EMPTY], Cycle::fromCurrentCycle([$now], now()->addWeeks(4))->refusalAgainstUnits($reserved));
    }

    /**
     * Since when this cycle's renewing configuration has held: the NEWEST of
     * its recurring blocks' starts (a block Starlink re-made after an
     * operation means the operation came before it), and nothing at all when
     * one recurring block states no start — an operation cannot be placed
     * in this cycle against a start nobody gave (ProviderCurrentCycleUpgradeProof).
     */
    public function test_the_cycle_says_since_when_its_renewing_configuration_held(): void
    {
        $renewed = $this->block(self::B50, 1, Cycle::TYPE_RECURRING, '2026-11-05T00:00:03.412Z');
        $remade = $this->block(self::B500, 1, Cycle::TYPE_RECURRING, '2026-11-08T09:00:00Z');
        $oneOff = $this->block(self::B50, 1, Cycle::TYPE_ONE_TIME, '2026-11-09T12:00:00Z');

        $this->assertSame('2026-11-05T00:00:03.412000Z', Cycle::fromCurrentCycle([$renewed, $oneOff], now())->recurringSince?->format('Y-m-d\TH:i:s.u\Z'),
            'a one-off is not what renews');
        $this->assertSame('2026-11-08T09:00:00.000000Z', Cycle::fromCurrentCycle([$renewed, $remade], now())->recurringSince?->format('Y-m-d\TH:i:s.u\Z'), 'the newest start');
        $this->assertSame('2026-11-08T09:00:00.000000Z', Cycle::fromCurrentCycle([$remade, $renewed], now())->recurringSince?->format('Y-m-d\TH:i:s.u\Z'), 'in any order');
        $undated = ['starts_at' => null] + $remade;
        $this->assertNull(Cycle::fromCurrentCycle([$renewed, $undated], now())->recurringSince, 'one recurring block with no start');
        $this->assertNull(Cycle::fromCurrentCycle([$undated, $renewed], now())->recurringSince, 'in any order');
        $this->assertNull(Cycle::fromCurrentCycle([['starts_at' => 'not a date'] + $renewed], now())->recurringSince, 'an unreadable start');
        // An expired recurring block is no part of this cycle, and neither is its start.
        $expired = $this->block(self::B50, 1, Cycle::TYPE_RECURRING, '2026-11-20T00:00:00Z', now()->subDay()->toISOString());
        $this->assertSame('2026-11-05T00:00:03.412000Z', Cycle::fromCurrentCycle([$renewed, $expired], now())->recurringSince?->format('Y-m-d\TH:i:s.u\Z'));
    }

    private function assertBindsNothing(StarlinkAccount $account, array $read, string $reason): void
    {
        $before = $account->fresh()->only(StarlinkAccount::CATEGORY_COMMERCIAL);
        $result = $this->apply($account, $read);
        $this->assertSame(['held', $reason, false], [$result['state'], $result['reason'], $result['applied'] ?? false]);
        $this->assertSame($before, $account->fresh()->only(StarlinkAccount::CATEGORY_COMMERCIAL), 'plan, price and quote are frozen');
        $this->assertDatabaseMissing('audit_events', ['action' => 'account.fixed_plan_bound_from_provider_read']);
    }

    private function account(string $planKey): StarlinkAccount
    {
        $account = StarlinkAccount::createWithNumber(['account_number' => 'M'.random_int(1000, 9999), 'service_status' => 'فعال', 'acc_number' => 'ACC-1']);
        $account->forceFill(['commercial_plan_id' => $this->planId($planKey), 'commercial_plan_price_id' => $this->prices[$planKey]->id,
            'updated_at' => now()->subMinute()])->saveQuietly();

        return $account->fresh();
    }

    private function planId(string $key): int
    {
        return (int) $this->prices[$key]->commercial_plan_id;
    }

    private function block(string $product, int $count, string $type, string $start = '2026-11-05', ?string $expires = null): array
    {
        return ['product_id' => $product, 'count' => $count, 'bytes' => $count * 50_000_000_000, 'type' => $type,
            'starts_at' => $start, 'expires_at' => $expires ?? now()->addWeeks(3)->toISOString()];
    }

    /** @param list<array{0:string,1:int}> $reserved */
    private function priority(array $reserved, array $current, ?int $usageLimit = null): array
    {
        $bytes = [self::B50 => 50_000_000_000, self::B500 => 500_000_000_000];

        return $this->payload(self::BASE, 'DP-1', true, ['data_pool_id' => 'DP-1', 'base_product_id' => self::BASE, 'data_product_type' => 'Land',
            'usage_limit_bytes' => $usageLimit, 'automatic_top_up' => false,
            'recurring' => array_map(fn (array $b): array => ['product_id' => $b[0], 'units' => $b[1], 'unit_bytes' => $bytes[$b[0]]], $reserved),
            'current_cycle' => $current]);
    }

    private function payload(string $productId, ?string $poolId, bool $fromPool, ?array $pool): array
    {
        return ['client_operation_id' => '11111111-1111-4111-8111-111111111111', 'extension_version' => '0.20.1',
            'observed_at' => now()->subSeconds(5)->toISOString(),
            'account' => ['provider_account_reference' => 'ACC-1'],
            'service_line' => ['service_line_id' => 'LINE', 'account_reference_id' => 'ACC-1', 'subscription' => [
                'active' => true, 'is_suspended' => false, 'is_paused' => false, 'product_id' => $productId,
                'subscription_reference_id' => 'SUB', 'data_pool_id' => $poolId, 'consume_from_pool' => $fromPool,
                'delayed_product_id' => null, 'delayed_data_pool_id' => null, 'is_standby' => false, 'is_standby_pending' => false]],
            'data_pool' => $pool];
    }

    /** @return array{0:string,1:string} */
    private function stateOf(array $read): array
    {
        $match = $this->resolve($read);

        return [$match['state'], $match['reason']];
    }

    private function resolve(array $read): array
    {
        return app(ProviderFixedPlanResolver::class)->resolve(ProviderSnapshot::fromValidated($read));
    }

    private function apply(StarlinkAccount $account, array $read): array
    {
        return DB::transaction(fn (): array => app(ProviderFixedPlanBinding::class)
            ->apply($account->fresh(), ProviderSnapshot::fromValidated($read), $this->actor, 'live', $account->fresh()->getAttributes()));
    }
}
