<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts\InventoryDrift;

use App\Models\User;
use App\Modules\Accounts\Enums\ServiceStatus;
use App\Modules\Accounts\Models\CommercialPlan;
use App\Modules\Accounts\Models\CommercialPlanPrice;
use App\Modules\Accounts\Models\ProviderSyncRun;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\Billing\BillingAccountAllocator;
use App\Modules\Accounts\Services\BulkEdit\AccountBulkEditService;
use App\Modules\Accounts\Services\BulkEdit\AccountBulkOperation;
use App\Modules\Accounts\Services\InventoryDrift\HermesAttribution;
use App\Modules\Accounts\Services\Plans\FixedPlanReadMapProvisioning;
use App\Modules\Accounts\Services\ProviderSync\ProviderSnapshot;
use App\Modules\Accounts\Services\UnifiedAccountService;
use App\Platform\Audit\AuditEvent;
use App\Platform\Audit\AuditLogger;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Console\GrantExplicitPermissionCommand;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\RunsInventoryDrift;
use Tests\Feature\Concerns\SyncsProviderSnapshots;
use Tests\TestCase;

/**
 * Whose change it was: the inventory worker's own provider syncs against a
 * member of staff's, through the real Provider Sync.
 *
 * The scan of account 1300 finishes at 12:30 Damascus time (09:30 UTC). The
 * worker is a paired LEVANT user like any other; what tells its syncs apart
 * is the ledger's operation ids and, when given, its user id.
 */
final class InventoryDriftAttributionTest extends TestCase
{
    use RefreshDatabase;
    use RunsInventoryDrift;
    use SyncsProviderSnapshots;

    private User $hermes;

    private User $staff;

    private CarbonImmutable $scan;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-11-20 09:00:00', 'UTC'));
        $this->hermes = User::factory()->create(['email' => 'h-a@example.test']);
        $this->staff = User::factory()->create(['email' => 'staff@example.test']);
        $this->bindFakeSyncAccess();
        $this->scan = CarbonImmutable::parse('2026-11-20 09:30:00', 'UTC');
    }

    /** The default line, read now, under the given operation id. */
    private function snap(?string $operation = null): ProviderSnapshot
    {
        return $this->snapshot([
            'client_operation_id' => $operation ?? (string) Str::uuid(),
            'observed_at' => CarbonImmutable::now()->utc()->format('Y-m-d\\TH:i:s\\Z'),
        ]);
    }

    public function test_the_workers_own_sync_after_the_scan_is_hermes_only(): void
    {
        $this->account('1300', ['account_name' => 'OLD']);
        $operation = (string) Str::uuid();
        $this->travelTo($this->scan->addMinutes(10));
        $this->assertTrue($this->sync($this->hermes, $this->snap($operation))->applied);

        $audits = AuditEvent::query()->count();
        $runs = ProviderSyncRun::query()->count();
        $stamp = DB::table('starlink_accounts')->value('updated_at');

        // No user id given: the ledger's operation id alone attributes it.
        $account = $this->accountIn($this->drift($this->writeLedger([['1300', self::damascus($this->scan), [$operation]]])), '1300');

        // Read-only: the report left no audit row, no run, no account write.
        $this->assertSame([$audits, $runs, $stamp], [AuditEvent::query()->count(), ProviderSyncRun::query()->count(), DB::table('starlink_accounts')->value('updated_at')]);

        $this->assertSame('hermes_only', $account['status']);
        $this->assertNotSame([], $account['changes']);
        foreach ($account['changes'] as $change) {
            $this->assertTrue($change['is_hermes'], $change['source'].' was not attributed to the worker');
            $this->assertSame($this->hermes->id, $change['actor_user_id']);
        }
        $this->assertContains('provider_sync', $this->pathsOf($account));
        $this->assertNull($account['unattributed_change'], 'the sync\'s own write of updated_at was left unexplained');
    }

    public function test_the_workers_user_id_attributes_a_sync_its_ledger_forgot(): void
    {
        $this->account('1300', ['account_name' => 'OLD']);
        $this->travelTo($this->scan->addMinutes(10));
        $this->sync($this->hermes, $this->snap());

        $account = $this->accountIn($this->drift(
            $this->writeLedger([['1300', self::damascus($this->scan), []]]),
            ['--hermes-user' => (string) $this->hermes->id],
        ), '1300');

        $this->assertSame('hermes_only', $account['status']);
    }

    public function test_the_same_sync_by_a_member_of_staff_is_a_change_after_the_scan(): void
    {
        $this->account('1300', ['account_name' => 'OLD']);
        $this->travelTo($this->scan->addMinutes(10));
        $this->sync($this->staff, $this->snap());

        $report = $this->drift(
            $this->writeLedger([['1300', self::damascus($this->scan), [(string) Str::uuid()]]], $this->hermes->id),
        );
        $account = $this->accountIn($report, '1300');

        $this->assertSame('changed_after_scan', $account['status']);
        $sync = collect($account['changes'])->firstWhere('source', 'provider_sync_runs');
        $this->assertSame('provider_sync', $sync['path']);
        $this->assertSame($this->staff->id, $sync['actor_user_id']);
        $this->assertFalse($sync['is_hermes']);
        $this->assertContains('account_name', $sync['fields']);
    }

    public function test_a_ledger_operation_id_cannot_make_a_member_of_staffs_sync_the_workers(): void
    {
        // The ledger lists an id the staff member's sync carried. With the
        // worker's user known, the actor decides — and the disagreement is said.
        $this->account('1300', ['account_name' => 'OLD']);
        $operation = (string) Str::uuid();
        $this->travelTo($this->scan->addMinutes(10));
        $this->sync($this->staff, $this->snap($operation));

        $account = $this->accountIn($this->drift(
            $this->writeLedger([['1300', self::damascus($this->scan), [$operation]]], $this->hermes->id),
        ), '1300');

        $this->assertSame('changed_after_scan', $account['status']);
        // The run itself — the one record that carries the listed id — stays the staff member's.
        $run = collect($account['changes'])->firstWhere('source', 'provider_sync_runs');
        $this->assertSame([$this->staff->id, false, HermesAttribution::ANOMALY_FOREIGN_ACTOR], [$run['actor_user_id'], $run['is_hermes'], $run['anomaly']]);
        $this->assertContains(HermesAttribution::ANOMALY_FOREIGN_ACTOR, array_column($account['anomalies'], 'anomaly'));
    }

    public function test_a_change_before_the_scan_is_not_reported(): void
    {
        $this->account('1300', ['account_name' => 'OLD']);
        $this->travelTo($this->scan->subMinute());
        $this->sync($this->staff, $this->snap());
        $this->travelTo($this->scan->addHour());

        $account = $this->accountIn($this->drift(
            $this->writeLedger([['1300', self::damascus($this->scan), []]], $this->hermes->id),
        ), '1300');

        $this->assertSame('unchanged_after_scan', $account['status']);
        $this->assertTrue($account['certain']);
        $this->assertSame([], $account['changes']);
        $this->assertNull($account['unattributed_change']);
    }

    public function test_a_sync_after_the_scan_that_changed_nothing_is_an_observation(): void
    {
        $this->account('1300', ['account_name' => 'OLD']);
        $this->travelTo($this->scan->subMinutes(5));
        $this->sync($this->staff, $this->snap());
        $this->travelTo($this->scan->addMinutes(10));
        $again = $this->sync($this->staff, $this->snap());
        $this->assertFalse($again->applied, 'the second read was expected to find the line current');

        $account = $this->accountIn($this->drift(
            $this->writeLedger([['1300', self::damascus($this->scan), []]], $this->hermes->id),
        ), '1300');

        $this->assertSame('unchanged_after_scan', $account['status']);
        $this->assertSame([], $account['changes']);
        $this->assertContains('observation:provider_sync', array_column($account['observations'], 'path'));
        $this->assertContains('observation:provider_sync.synced', array_column($account['observations'], 'path'));
    }

    public function test_the_scans_own_sync_in_the_scans_second_is_inside_the_scan(): void
    {
        // Stored times are whole seconds: the worker's sync at 09:29:59.6 and
        // its scan at 09:30:00.4 share a second only after truncation. That is
        // the scan's own sync, not a change after it.
        $this->account('1300', ['account_name' => 'OLD']);
        $operation = (string) Str::uuid();
        $this->travelTo($this->scan);
        $this->sync($this->hermes, $this->snap($operation));

        $account = $this->accountIn($this->drift($this->writeLedger([
            ['1300', '2026-11-20T12:30:00.400+03:00', [$operation]],
        ], $this->hermes->id)), '1300');

        $this->assertSame('unchanged_after_scan', $account['status']);
        $this->assertNull($account['unattributed_change']);
    }

    public function test_a_staff_change_in_the_scans_own_second_is_shown(): void
    {
        // The control for the test above: the same second, somebody else.
        $this->account('1300', ['account_name' => 'OLD']);
        $this->travelTo($this->scan);
        $this->sync($this->staff, $this->snap());

        $account = $this->accountIn($this->drift($this->writeLedger([
            ['1300', '2026-11-20T12:30:00.400+03:00', []],
        ], $this->hermes->id)), '1300');

        $this->assertSame('changed_after_scan', $account['status']);
    }

    public function test_stored_times_are_read_in_the_application_timezone(): void
    {
        // LEVANT stores naive local times. Were the application on Damascus
        // time, 12:20 stored would be 09:20 UTC — before a 09:30 UTC scan —
        // and 12:40 would be after it. Read as UTC, both would be "after".
        $zone = date_default_timezone_get();
        date_default_timezone_set('Asia/Damascus');
        config(['app.timezone' => 'Asia/Damascus']);
        try {
            $this->account('1300', ['account_name' => 'OLD']);
            $this->account('1301', ['account_name' => 'OLD']);
            $this->travelTo($this->scan->subMinutes(10));
            app(UnifiedAccountService::class)->update(User::factory()->admin()->create(), StarlinkAccount::query()->where('account_number', '1300')->firstOrFail(), ['account_name' => 'BEFORE']);
            $this->travelTo($this->scan->addMinutes(10));
            app(UnifiedAccountService::class)->update(User::factory()->admin()->create(), StarlinkAccount::query()->where('account_number', '1301')->firstOrFail(), ['account_name' => 'AFTER']);
            $this->assertSame('2026-11-20 12:40:00', (string) DB::table('starlink_accounts')->where('account_number', '1301')->value('updated_at'), 'the fixture did not store local time');

            $report = $this->drift($this->writeLedger([
                ['1300', '2026-11-20T09:30:00Z', []], ['1301', '2026-11-20T09:30:00Z', []],
            ]));
        } finally {
            date_default_timezone_set($zone);
            config(['app.timezone' => $zone]);
        }

        $this->assertSame('unchanged_after_scan', $this->accountIn($report, '1300')['status']);
        $after = $this->accountIn($report, '1301');
        $this->assertSame('changed_after_scan', $after['status']);
        $this->assertSame('2026-11-20T09:40:00Z', $after['changes'][0]['at']);
    }

    public function test_fifty_two_bit_ids_round_trip_exactly(): void
    {
        // 2^52 + 1: past float32, inside a JavaScript double — and far enough
        // out that any float on the way would show in the low digits.
        $bigId = 4503599627370497;
        $worker = User::factory()->create(['email' => 'big@example.test']);
        $worker->forceFill(['id' => $bigId])->save();
        $worker = User::query()->findOrFail($bigId);
        $this->account('1300', ['account_name' => 'OLD']);
        $operation = 'A3F1C2D4-5B6E-4F70-8192-A3B4C5D6E7F8';
        $this->travelTo($this->scan->addMinutes(10));
        $this->sync($worker, $this->snap(strtolower($operation)));

        foreach ([$bigId, (string) $bigId] as $written) {
            $report = $this->drift($this->writeLedger([['1300', self::damascus($this->scan), [$operation]]], $written, 'ledger-'.gettype($written).'.json'));

            $this->assertSame($bigId, $report['hermes_user_id']);
            $account = $this->accountIn($report, '1300');
            $this->assertSame('hermes_only', $account['status']);
            $sync = collect($account['changes'])->firstWhere('source', 'provider_sync_runs');
            $this->assertSame($bigId, $sync['actor_user_id']);
            $this->assertSame(strtolower($operation), $sync['operation_id']);
        }

        // And as text: the integer is in the file exactly, never 4.5035996273705e+15.
        $out = $this->inventoryPath('raw.json');
        $this->artisan('accounts:inventory-drift', [
            '--ledger' => $this->writeLedger([['1300', self::damascus($this->scan), [$operation]]], null, 'ledger-raw.json'),
            '--hermes-user' => (string) $bigId, '--out' => $out,
        ])->assertSuccessful();
        $this->assertStringContainsString('"hermes_user_id": 4503599627370497,', (string) file_get_contents($out));
        $this->assertStringContainsString('"actor_user_id": 4503599627370497,', (string) file_get_contents($out));
        $this->assertSame(1, ProviderSyncRun::query()->where('actor_user_id', $bigId)->count());
    }

    public function test_a_fixed_plan_the_sync_binds_is_named_attributed_and_proven_by_its_operation_id(): void
    {
        $prices = $this->twoLinesOnTheHundredGbPlan(['1300', '1301']);
        $begin = $this->exportInventory('begin.json');
        $this->travelTo($this->scan->addMinutes(10));
        $byStaff = $this->sync($this->staff, $this->unlimitedRead('1300', (string) Str::uuid()));
        $this->assertTrue($byStaff->fixedPlanBinding['applied'] ?? false, (string) ($byStaff->fixedPlanBinding['reason'] ?? 'no binding'));
        $operation = (string) Str::uuid();
        $this->assertTrue($this->sync($this->hermes, $this->unlimitedRead('1301', $operation))->fixedPlanBinding['applied'] ?? false);
        $this->travelTo($this->scan->addMinutes(20));
        $end = $this->exportInventory('end.json');

        // No worker user given: the binding is the worker's because the run
        // that wrote it is — linked by the operation id the binding records,
        // never by its time or its actor alone.
        $report = $this->drift($this->writeLedger([
            ['1300', self::damascus($this->scan), []],
            ['1301', self::damascus($this->scan), [$operation]],
        ]), ['--begin-export' => $begin, '--end-export' => $end]);

        $staff = collect($this->accountIn($report, '1300')['changes'])->firstWhere('path', 'fixed_plan_binding');
        $this->assertSame(['account.fixed_plan_bound_from_provider_read', $this->staff->id, false], [$staff['action'], $staff['actor_user_id'], $staff['is_hermes']]);
        $this->assertSame('changed_after_scan', $this->accountIn($report, '1300')['status']);
        $worker = $this->accountIn($report, '1301');
        $this->assertSame('hermes_only', $worker['status']);
        $binding = collect($worker['changes'])->firstWhere('path', 'fixed_plan_binding');
        $this->assertTrue($binding['is_hermes']);
        $this->assertSame(strtolower($operation), $binding['hermes_via_operation_id']);
        $this->assertSame(strtolower($operation), $binding['sync_operation_id']);

        // The plan and price it bound are recorded by the binding and its
        // period, so the end values are proven the worker's: a sync that
        // moves plans on many accounts is not made noisy by them.
        $fields = collect($worker['field_diff']['fields'])->keyBy('field');
        foreach (['commercial_plan_id' => $prices['legacy-unlimited']->commercial_plan_id, 'commercial_plan_price_id' => $prices['legacy-unlimited']->id] as $column => $bound) {
            $this->assertSame(['hermes_sync', $bound], [$fields[$column]['class'], $fields[$column]['after']], $column);
            $this->assertArrayNotHasKey('reason', $fields[$column]);
            $this->assertContains('account_commercial_plan_periods', array_column($fields[$column]['by'], 'source'));
        }
        $this->assertSame('changed_after_scan', collect($this->accountIn($report, '1300')['field_diff']['fields'])->firstWhere('field', 'commercial_plan_id')['class']);
    }

    public function test_a_price_rewritten_untraced_after_the_workers_binding_is_unattributed(): void
    {
        $prices = $this->twoLinesOnTheHundredGbPlan(['1301']);
        $begin = $this->exportInventory('begin.json');
        $this->travelTo($this->scan->addMinutes(10));
        $operation = (string) Str::uuid();
        $this->assertTrue($this->sync($this->hermes, $this->unlimitedRead('1301', $operation))->fixedPlanBinding['applied'] ?? false);
        $this->travelTo($this->scan->addMinutes(15));
        $plan = CommercialPlan::forceCreate(['key' => 'by-hand', 'name_ar' => 'by-hand', 'configuration_kind' => 'fixed', 'status' => 'active']);
        $other = CommercialPlanPrice::query()->create(['commercial_plan_id' => $plan->id, 'currency' => 'USD',
            'minor_unit_exponent' => 2, 'sell_price_minor' => 14000, 'supplier_price_minor' => 100, 'billing_cycle' => 'monthly',
            'effective_from' => now()->subWeeks(2)]);
        DB::table('starlink_accounts')->where('account_number', '1301')->update(['commercial_plan_price_id' => $other->id]);
        $this->travelTo($this->scan->addMinutes(20));
        $end = $this->exportInventory('end.json');

        $worker = $this->accountIn($this->drift(
            $this->writeLedger([['1301', self::damascus($this->scan), [$operation]]]),
            ['--begin-export' => $begin, '--end-export' => $end],
        ), '1301');

        $fields = collect($worker['field_diff']['fields'])->keyBy('field');
        $this->assertSame(['unattributed', 'value_differs_from_last_write'], [$fields['commercial_plan_price_id']['class'], $fields['commercial_plan_price_id']['reason']]);
        $this->assertSame('unattributed', $worker['status']);
        // The control beside it: the plan id the binding wrote still stands, and is proven.
        $this->assertSame('hermes_sync', $fields['commercial_plan_id']['class']);
    }

    public function test_a_record_naming_the_workers_sync_but_written_by_somebody_else_is_theirs(): void
    {
        $account = $this->account('1300', ['account_name' => 'OLD']);
        $operation = (string) Str::uuid();
        $this->travelTo($this->scan->addMinutes(10));
        $this->assertTrue($this->sync($this->hermes, $this->snap($operation))->applied);
        // A plan binding's audit row that names the worker's sync, written by
        // another account: the id links it to the act, but only the run's own
        // actor inherits the run's verdict.
        app(AuditLogger::class)->success('accounts', 'account.fixed_plan_bound_from_provider_read', $this->staff, [
            'account_id' => $account->id, 'sync_operation_id' => $operation,
        ]);

        $result = $this->accountIn($this->drift($this->writeLedger([['1300', self::damascus($this->scan), [$operation]]])), '1300');

        $this->assertSame('changed_after_scan', $result['status']);
        $forged = collect($result['changes'])->firstWhere('path', 'fixed_plan_binding');
        $this->assertSame([$this->staff->id, false, strtolower($operation)], [$forged['actor_user_id'], $forged['is_hermes'], $forged['sync_operation_id']]);
        $this->assertSame([true], array_values(array_unique(array_column(
            array_filter($result['changes'], static fn (array $c): bool => $c['path'] === 'provider_sync'), 'is_hermes',
        ))), 'the run and its own audit row stopped being the worker\'s');
    }

    public function test_the_workers_account_acting_by_hand_inside_its_own_sync_is_not_the_sync(): void
    {
        // No worker user given, and the worker paired as an account a person
        // also uses. Each account is synced under a ledger-listed operation id
        // and, in the same second, written by hand from the same account: a
        // web edit, a billing commit, a bulk status edit. Sharing the actor and
        // the run's window is not being the run's — only what the sync itself
        // wrote, linked to it, is the worker's.
        $shared = User::factory()->admin()->create(['email' => 'shared@example.test']);
        foreach (['1300', '1301', '1302'] as $number) {
            $this->account($number, ['account_name' => 'OLD']);
        }
        $this->travelTo($this->scan->addMinutes(10));
        $operations = [];
        foreach (['1300', '1301', '1302'] as $number) {
            $operations[$number] = (string) Str::uuid();
            $this->assertTrue($this->sync($shared, $this->ownLineRead($number, $operations[$number]))->applied, $number);
        }
        $accounts = StarlinkAccount::query()->pluck('id', 'account_number');
        app(UnifiedAccountService::class)->update($shared, StarlinkAccount::query()->findOrFail($accounts['1300']), ['account_name' => 'BY HAND']);
        $allocator = app(BillingAccountAllocator::class);
        $held = $allocator->reserve($shared, StarlinkAccount::query()->findOrFail($accounts['1301']), 2);
        $allocator->commit($shared, $held->reservation, StarlinkAccount::query()->findOrFail($accounts['1301']));
        $this->assertSame(1, app(AccountBulkEditService::class)->apply(
            $shared, [$accounts['1302']], AccountBulkOperation::from('service_status', ServiceStatus::Suspended->value),
        )['changed']);

        $report = $this->drift($this->writeLedger(array_map(
            fn (string $number): array => [$number, self::damascus($this->scan), [$operations[$number]]],
            ['1300', '1301', '1302'],
        )));

        $this->assertSame(['changed_after_scan', 'changed_after_scan', 'changed_after_scan'], array_map(
            fn (string $number): string => $this->accountIn($report, $number)['status'], ['1300', '1301', '1302'],
        ), 'a hand-made write was taken for the worker\'s sync');
        foreach (['1300' => 'web_edit', '1301' => 'billing_allocator', '1302' => 'bulk_edit'] as $key => $path) {
            $number = (string) $key;
            $account = $this->accountIn($report, $number);
            $byHand = array_filter($account['changes'], static fn (array $c): bool => $c['path'] === $path);
            $this->assertNotSame([], $byHand, "{$number}: no {$path} change");
            foreach ($byHand as $change) {
                $this->assertSame([$shared->id, false], [$change['actor_user_id'], $change['is_hermes']], "{$number}: {$change['action']}");
                $this->assertArrayNotHasKey('hermes_via_operation_id', $change);
            }
            // The control: the run, and what the run itself wrote, are still the worker's.
            $sync = array_filter($account['changes'], static fn (array $c): bool => $c['path'] === 'provider_sync');
            $this->assertCount(2, $sync, "{$number}: the run and its own audit row");
            $this->assertSame([true], array_values(array_unique(array_column($sync, 'is_hermes'))), $number);
        }
        // The sync's own status transition on 1302 is linked to its run, not
        // to the bulk edit that followed it in the same second.
        $transitions = array_values(array_filter($this->accountIn($report, '1302')['changes'],
            static fn (array $c): bool => $c['action'] === 'account.service_status_transitioned'));
        $this->assertSame([['service_status', true], ['bulk_edit', false]], array_map(
            static fn (array $c): array => [$c['path'], $c['is_hermes']], $transitions,
        ));
    }

    /**
     * Two fixed plans with their read maps, and the given lines on the 100 GB
     * plan, as LEVANT held them before the batch.
     *
     * @param  list<string>  $numbers
     * @return array<string,CommercialPlanPrice>
     */
    private function twoLinesOnTheHundredGbPlan(array $numbers): array
    {
        config(['accounts.dynamic_plans_enabled' => false, 'accounts.provider_fixed_plan_sync_mode' => 'live']);
        $reviewer = User::factory()->admin()->create();
        app(PlatformPermissionService::class)->bootstrapGrant($reviewer, PlatformPermissionService::PLANS_MANAGE, new GrantExplicitPermissionCommand);
        $prices = [];
        foreach (['legacy-unlimited' => [null, true, 13000], 'legacy-100gb' => [100, false, 6500]] as $key => [$gb, $unlimited, $sell]) {
            $plan = CommercialPlan::forceCreate(['key' => $key, 'name_ar' => $key, 'data_allowance_gb' => $gb, 'is_unlimited' => $unlimited,
                'configuration_kind' => 'fixed', 'status' => 'active']);
            $prices[$key] = CommercialPlanPrice::query()->create(['commercial_plan_id' => $plan->id, 'currency' => 'USD',
                'minor_unit_exponent' => 2, 'sell_price_minor' => $sell, 'supplier_price_minor' => 100, 'billing_cycle' => 'monthly',
                'effective_from' => now()->subMonth()]);
        }
        $provisioning = app(FixedPlanReadMapProvisioning::class);
        $provisioning->run($reviewer->fresh(), true, $provisioning->run()['digest']);
        foreach ($numbers as $number) {
            $this->account($number, self::lineOf($number) + ['service_status' => 'فعال', 'financial_value_amount' => '65.00', 'account_name' => 'CUSTOMER NAME',
                'commercial_plan_id' => $prices['legacy-100gb']->commercial_plan_id, 'commercial_plan_price_id' => $prices['legacy-100gb']->id,
                'updated_at' => now()->subMinutes(30)]);
        }

        return $prices;
    }

    /** The default line, read now, with identifiers of its own so several accounts can be synced side by side. */
    private function ownLineRead(string $number, string $operation): ProviderSnapshot
    {
        $acc = 'ACC-DF-15668511-24635-'.substr($number, -2);
        $payload = $this->payload([
            'client_operation_id' => $operation,
            'observed_at' => CarbonImmutable::now()->utc()->format('Y-m-d\\TH:i:s\\Z'),
            'alias_evidence' => $this->aliases('ahmadsyria'.$number.'@shamstar.site'),
        ]);
        $payload['account']['provider_account_reference'] = $acc;
        $payload['billing']['account_reference'] = $acc;
        $payload['service_line']['account_reference_id'] = $acc;
        $payload['service_line']['service_line_id'] = 'SL-'.$number;
        $payload['service_line']['terminal'] = [
            'dish_serial_number' => '4PBA06808'.$number.'CT',
            'kit_number' => 'KIT40677'.$number.'WWC',
            'user_terminal_id' => '2130880c-80616403-d992'.$number,
        ];

        return ProviderSnapshot::fromValidated($payload);
    }

    /** @return array{serial_number:string,kit_number:string,ut_number:string,acc_number:string} one line's identity, as LEVANT and Starlink both hold it */
    private static function lineOf(string $number): array
    {
        return $number === '1300'
            ? ['serial_number' => self::SERIAL, 'kit_number' => self::KIT, 'ut_number' => self::UT, 'acc_number' => self::ACC]
            : ['serial_number' => '4PBA068083779CT', 'kit_number' => 'KIT406770603WWC', 'ut_number' => '2130880c-80616403-d992e657', 'acc_number' => 'ACC-DF-15668511-24635-50'];
    }

    /** A clean read of the line as Roam Unlimited, the way 0.20.x reports a fixed plan. */
    private function unlimitedRead(string $number, string $operation): ProviderSnapshot
    {
        $email = 'ahmadsyria'.$number.'@shamstar.site';
        $payload = $this->payload([
            'client_operation_id' => $operation, 'extension_version' => '0.20.1',
            'observed_at' => CarbonImmutable::now()->subSeconds(10)->utc()->format('Y-m-d\\TH:i:s\\Z'),
            'alias_evidence' => [['source' => 'auth_rp_user', 'email' => $email], ['source' => 'auth_user', 'email' => $email]],
            'data_pool' => null,
        ]);
        $line = self::lineOf($number);
        $payload['service_line']['service_line_id'] = 'SL-'.$number;
        $payload['service_line']['terminal'] = ['dish_serial_number' => $line['serial_number'], 'kit_number' => $line['kit_number'], 'user_terminal_id' => $line['ut_number']];
        $payload['account']['provider_account_reference'] = $line['acc_number'];
        $payload['service_line']['account_reference_id'] = $line['acc_number'];
        $payload['billing']['account_reference'] = $line['acc_number'];
        $payload['service_line']['subscription'] = [
            'product_id' => self::UNLIMITED, 'product_description' => 'Plan', 'active' => true, 'is_suspended' => false, 'is_paused' => false,
            'subscription_reference_id' => 'SUB-'.$number, 'is_standby' => false, 'is_standby_pending' => false,
            'delayed_product_id' => null, 'delayed_data_pool_id' => null, 'data_pool_id' => null, 'consume_from_pool' => false,
        ];

        return ProviderSnapshot::fromValidated($payload);
    }

    public function test_a_malformed_ledger_is_refused_by_name(): void
    {
        $this->account('1300');
        $cases = [
            'ledger_scanned_at_invalid' => [['1300', '2026-11-20T09:30:00', []]],
            'ledger_sync_operation_id_invalid' => [['1300', self::damascus($this->scan), ['not-a-uuid']]],
            'ledger_account_duplicated' => [['1300', self::damascus($this->scan), []], ['1300', self::damascus($this->scan), []]],
        ];
        foreach ($cases as $reason => $accounts) {
            $output = $this->driftRefusal($this->writeLedger($accounts, null, $reason.'.json'));
            $this->assertStringContainsString($reason, $output);
        }

        $ledger = $this->writeLedger([['1300', self::damascus($this->scan), []]], $this->hermes->id, 'conflict.json');
        $this->assertStringContainsString('hermes_user_conflict', $this->driftRefusal($ledger, ['--hermes-user' => (string) $this->staff->id]));
        $this->assertStringContainsString('hermes_user_not_found', $this->driftRefusal(
            $this->writeLedger([['1300', self::damascus($this->scan), []]], null, 'unknown-user.json'),
            ['--hermes-user' => '999999'],
        ));
        $this->assertStringContainsString('ledger_hermes_user_id_invalid', $this->driftRefusal(
            $this->writeLedger([['1300', self::damascus($this->scan), []]], '4.5e15', 'float.json'),
        ));

        // The control: the same ledger, well formed, is accepted.
        $this->assertSame('unchanged_after_scan', $this->accountIn($this->drift($ledger), '1300')['status']);
    }

    public function test_a_ledger_account_levant_never_held_is_not_found_rather_than_unchanged(): void
    {
        $report = $this->drift($this->writeLedger([['9999', self::damascus($this->scan), []]]));

        $this->assertSame('not_found', $this->accountIn($report, '9999')['status']);
        $this->assertSame(1, $report['totals']['not_found']);
        $this->assertSame(0, $report['totals']['unchanged_after_scan']);
    }

    public function test_a_ledger_sync_levant_never_recorded_is_an_anomaly(): void
    {
        $this->account('1300');
        $recorded = (string) Str::uuid();
        $this->travelTo($this->scan->subMinutes(5));
        $this->sync($this->hermes, $this->snap($recorded));
        $lost = (string) Str::uuid();

        $account = $this->accountIn($this->drift(
            $this->writeLedger([['1300', self::damascus($this->scan), [$recorded, $lost]]], $this->hermes->id),
        ), '1300');

        $missing = array_column(array_filter($account['anomalies'], static fn (array $a): bool => $a['anomaly'] === 'ledger_operation_id_not_recorded'), 'operation_id');
        $this->assertSame([$lost], array_values($missing));
    }
}
