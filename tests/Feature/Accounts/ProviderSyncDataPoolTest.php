<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Models\User;
use App\Modules\Accounts\Models\AccountProviderDataPoolReading;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\ProviderSync\ProviderSnapshot;
use App\Modules\StarlinkHelper\Http\Requests\SyncProviderSnapshotRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Validator;
use Tests\Feature\Concerns\SyncsProviderSnapshots;
use Tests\TestCase;

/**
 * A Priority line's blocks, read by a clean LIVE sync and kept as evidence.
 *
 * Shaped like M2049 (2026-10-31): Local Priority, one 500 GB block renewing
 * each cycle, this cycle's block prorated to 411.29 GB. LEVANT holds the
 * account on 100 GB at 65 — and must keep holding it: the owner reconciles the
 * estate by hand, so a sync records the pool and changes no plan and no money.
 */
final class ProviderSyncDataPoolTest extends TestCase
{
    use RefreshDatabase;
    use SyncsProviderSnapshots;

    private const BASE = 'cy-consumer-local-priority-terminal-access-fee';

    private const BLOCK_500 = 'cy-consumer-local-priority-500gb-data-block';

    private const POOL = 'DP-DF-ac64f567-0fe7-4255-9996-cc69e8c410b5';

    private User $actor;

    private StarlinkAccount $target;

    protected function setUp(): void
    {
        parent::setUp();
        config(['accounts.dynamic_plans_enabled' => true]);
        $this->bindFakeSyncAccess();
        $this->actor = User::factory()->create();
        $this->target = $this->account('1300', [
            'serial_number' => self::SERIAL, 'kit_number' => self::KIT, 'ut_number' => self::UT, 'acc_number' => self::ACC,
            'account_name' => 'CUSTOMER NAME', 'service_status' => 'فعال', 'financial_value_amount' => '65.00', 'package' => '100gb',
        ]);
    }

    public function test_a_priority_lines_pool_is_recorded_and_no_plan_or_money_moves(): void
    {
        $this->sync($this->actor, $this->snapshot($this->priority()));

        $reading = AccountProviderDataPoolReading::query()->findOrFail($this->target->id);
        $this->assertSame(self::POOL, $reading->data_pool_id);
        $this->assertSame(self::BASE, $reading->base_product_id);
        $this->assertSame([self::BLOCK_500 => 1], $reading->recurringUnits());
        $this->assertSame(411_290_322_581, $reading->current_blocks[0]['bytes'], 'bytes stay integers');
        $this->assertSame(411_290_322_581, $reading->usage_limit_bytes);
        $this->assertFalse($reading->automatic_top_up);

        $fresh = $this->target->fresh();
        $this->assertSame('65.00', (string) $fresh->financial_value_amount);
        $this->assertSame('100gb', $fresh->package);
        $this->assertNull($fresh->commercial_plan_id);
        $this->assertNull($fresh->commercial_price_quote_id);
        $this->assertDatabaseHas('audit_events', ['action' => 'account.provider_data_pool_read', 'result' => 'success']);
    }

    public function test_a_line_read_without_a_pool_is_recorded_as_having_none(): void
    {
        $this->sync($this->actor, $this->snapshot($this->priority()));
        $roam = $this->priority(poolId: null);
        unset($roam['data_pool']);

        $this->sync($this->actor, $this->snapshot($roam + ['observed_at' => now()->toIso8601String()]));

        $reading = AccountProviderDataPoolReading::query()->findOrFail($this->target->id);
        $this->assertNull($reading->data_pool_id);
        $this->assertNull($reading->recurring_blocks);
        $this->assertSame(2, $this->auditCount(), 'the pool going away is a change of its own');
    }

    public function test_a_pool_that_could_not_be_read_keeps_the_last_reading(): void
    {
        $this->sync($this->actor, $this->snapshot($this->priority()));
        $first = AccountProviderDataPoolReading::query()->findOrFail($this->target->id)->observed_at;

        $unread = $this->priority();
        $unread['data_pool'] = ['data_pool_id' => self::POOL, 'read_error' => 'http_503'];
        $this->sync($this->actor, $this->snapshot($unread + ['observed_at' => now()->toIso8601String()]));

        $reading = AccountProviderDataPoolReading::query()->findOrFail($this->target->id);
        $this->assertEquals($first, $reading->observed_at, 'an unread pool is not "no blocks"');
        $this->assertSame([self::BLOCK_500 => 1], $reading->recurringUnits());
    }

    public function test_a_pool_said_read_without_both_lists_is_unread_not_empty(): void
    {
        $this->sync($this->actor, $this->snapshot($this->priority()));
        $first = AccountProviderDataPoolReading::query()->findOrFail($this->target->id)->observed_at;

        $partial = $this->priority();
        unset($partial['data_pool']['recurring']);
        $this->assertTrue(Validator::make($this->payload($partial), SyncProviderSnapshotRequest::evidenceRules())->passes(), 'the sync itself is not refused');
        $this->sync($this->actor, $this->snapshot($partial + ['observed_at' => now()->toIso8601String()]));

        $reading = AccountProviderDataPoolReading::query()->findOrFail($this->target->id);
        $this->assertEquals($first, $reading->observed_at, 'a pool with a list missing was read as "no blocks"');
        $this->assertSame([self::BLOCK_500 => 1], $reading->recurringUnits());
    }

    public function test_a_pool_document_that_names_another_pool_is_not_recorded(): void
    {
        $other = $this->priority();
        $other['data_pool']['data_pool_id'] = 'DP-DF-00000000-0000-0000-0000-000000000000';

        $this->sync($this->actor, $this->snapshot($other));

        $this->assertNull(AccountProviderDataPoolReading::query()->find($this->target->id));
    }

    public function test_an_older_extension_leaves_the_reading_where_it_was(): void
    {
        $this->sync($this->actor, $this->snapshot($this->priority()));
        $before = AccountProviderDataPoolReading::query()->findOrFail($this->target->id)->observed_at;

        // 0.15.x and older: no pool key on the subscription, no pool section.
        $this->sync($this->actor, $this->snapshot(['observed_at' => now()->toIso8601String()]));

        $this->assertEquals($before, AccountProviderDataPoolReading::query()->findOrFail($this->target->id)->observed_at);
    }

    public function test_nothing_is_recorded_while_the_dynamic_catalog_is_off(): void
    {
        config(['accounts.dynamic_plans_enabled' => false]);

        $this->sync($this->actor, $this->snapshot($this->priority()));

        $this->assertNull(AccountProviderDataPoolReading::query()->find($this->target->id));
    }

    public function test_the_pool_is_evidence_in_the_fingerprint_only_when_it_was_reported(): void
    {
        $with = $this->payload($this->priority());
        $changed = $with;
        $changed['data_pool']['recurring'][0]['units'] = 2;
        $this->assertNotSame(ProviderSnapshot::fromValidated($with)->digest(), ProviderSnapshot::fromValidated($changed)->digest());

        // Without the keys the fingerprint is the one before pools were read —
        // the 0.7.0 fixture's pinned digest in ProviderSyncStandbyTest holds
        // that. Sent, even as "no pool", the key is evidence of its own.
        $without = $this->payload();
        $this->assertFalse(ProviderSnapshot::fromValidated($without)->dataPoolReported);
        $asked = $without;
        $asked['service_line']['subscription']['data_pool_id'] = null;
        $this->assertNotSame(ProviderSnapshot::fromValidated($without)->digest(), ProviderSnapshot::fromValidated($asked)->digest());
    }

    public function test_the_contract_accepts_the_pool_and_refuses_a_malformed_one(): void
    {
        $rules = SyncProviderSnapshotRequest::evidenceRules();
        $this->assertTrue(Validator::make($this->payload($this->priority()), $rules)->passes());

        foreach ([
            'units below zero' => fn (array &$p) => $p['data_pool']['recurring'][0]['units'] = -1,
            'a product id with a space' => fn (array &$p) => $p['data_pool']['recurring'][0]['product_id'] = 'cy-consumer local',
            'a pool id that is a URL' => fn (array &$p) => $p['data_pool']['data_pool_id'] = 'https://x/y',
            'a read error with prose' => fn (array &$p) => $p['data_pool']['read_error'] = 'Server said: token=abc',
            'twenty-one recurring entries' => fn (array &$p) => $p['data_pool']['recurring'] = array_fill(0, 21, ['product_id' => self::BLOCK_500, 'units' => 1]),
        ] as $case => $break) {
            $payload = $this->payload($this->priority());
            $break($payload);
            $this->assertTrue(Validator::make($payload, $rules)->fails(), $case);
        }
    }

    private function auditCount(): int
    {
        return \DB::table('audit_events')->where('action', 'account.provider_data_pool_read')->count();
    }

    /** @return array<string,mixed> overrides for a Local Priority line */
    private function priority(?string $poolId = self::POOL): array
    {
        return [
            'service_line' => [
                'subscription' => [
                    'product_id' => self::BASE,
                    'product_description' => 'اشتراك الأولوية المحلية',
                    'subscription_reference_id' => '1afaf4aa-d347-4c1c-9cfd-7f2ffdcbb337',
                    'data_pool_id' => $poolId,
                    'delayed_data_pool_id' => null,
                    'consume_from_pool' => $poolId !== null,
                    'active' => true,
                    'is_suspended' => false,
                    'is_paused' => false,
                ],
            ],
            'data_pool' => [
                'data_pool_id' => self::POOL,
                'base_product_id' => self::BASE,
                'data_product_type' => 'Land',
                'usage_limit_bytes' => 411_290_322_581,
                'automatic_top_up' => false,
                'recurring' => [['product_id' => self::BLOCK_500, 'units' => 1, 'unit_bytes' => 500_000_000_000]],
                'current_cycle' => [[
                    'product_id' => self::BLOCK_500, 'count' => 1, 'bytes' => 411_290_322_581, 'type' => 'RecurringPerBillingCycle',
                    'starts_at' => '2026-10-26T12:15:48.867767+00:00', 'expires_at' => '2026-11-21T00:00:00+00:00',
                ]],
            ],
        ];
    }
}
