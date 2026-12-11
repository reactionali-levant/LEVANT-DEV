<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts\InventoryDrift;

use App\Models\User;
use App\Modules\Accounts\Enums\AvailabilityStatus;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\CommercialPlan;
use App\Modules\Accounts\Models\CommercialPlanPrice;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\Accounts\Services\Billing\BillingAccountAllocator;
use App\Modules\Accounts\Services\DueDates\CurrentMonthDueDateRefresher;
use App\Modules\Accounts\Services\ExcelSync\ExcelAccountSyncService;
use App\Modules\Accounts\Services\InventoryDrift\InventorySnapshot;
use App\Modules\Accounts\Services\Plans\AccountCommercialPlanChange;
use App\Modules\Accounts\Services\UnifiedAccountService;
use App\Platform\Audit\AuditEvent;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Console\GrantExplicitPermissionCommand;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\RunsInventoryDrift;
use Tests\Feature\Concerns\SyncsProviderSnapshots;
use Tests\TestCase;

/**
 * The batch's two snapshots, and what the report makes of the difference.
 *
 * Timeline of the field-diff test, every account scanned at 09:30 UTC:
 *
 *     08:30  begin export
 *     09:00  the worker's own scan sync of 1300; a staff edit of 1310
 *     09:40  staff edit 1320, a workbook sync rewrites 1330, 1340 is
 *            deleted, 1350 is created, the due-date rollover moves 1360
 *     10:00  end export
 */
final class InventoryExportAndFieldDiffTest extends TestCase
{
    use RefreshDatabase;
    use RunsInventoryDrift;
    use SyncsProviderSnapshots;

    private User $hermes;

    private User $admin;

    private Classification $company;

    private Entity $branch;

    private DistributionPlace $place;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-11-20 08:00:00', 'UTC'));
        $this->bindFakeSyncAccess();
        $this->hermes = User::factory()->create(['email' => 'h-a@example.test']);
        $this->admin = User::factory()->admin()->create();
        $this->company = Classification::create(['name' => 'شركة الشام']);
        $this->branch = new Entity;
        $this->branch->forceFill(['classification_id' => $this->company->id, 'name' => 'الجهة'])->save();
        $this->place = new DistributionPlace;
        $this->place->forceFill(['entity_id' => $this->branch->id, 'name' => 'المستودع'])->save();
    }

    public function test_the_export_is_canonical_and_its_digest_is_stable(): void
    {
        $this->account('1300', ['financial_value_amount' => '95', 'payment_due_date' => '2026-11-15', 'payment_date' => '15',
            'billing_account' => 'bg.15', 'is_active' => true, 'classification_id' => $this->company->id]);
        $this->account('1301');
        $audits = AuditEvent::query()->count();

        $first = $this->exportInventory('first.json');
        $this->travel(1)->hours();
        $second = $this->exportInventory('second.json');

        $a = json_decode((string) file_get_contents($first), true, 512, JSON_THROW_ON_ERROR);
        $b = json_decode((string) file_get_contents($second), true, 512, JSON_THROW_ON_ERROR);
        $this->assertNotSame($a['exported_at'], $b['exported_at']);
        $this->assertSame($a['sha256'], $b['sha256'], 'the same estate hashed differently an hour later');
        $this->assertSame($a['rows'], $b['rows']);
        $this->assertSame(InventorySnapshot::digest($a['rows']), $a['sha256']);
        $this->assertSame(['all', 2], [$a['scope'], $a['row_count']]);

        $row = $a['rows'][0];
        $this->assertSame(InventorySnapshot::COLUMNS, array_keys($row));
        $this->assertSame(['1300', '95.00', '2026-11-15', '15', 'bg.15', true, $this->company->id, '2026-11-20T08:00:00Z'],
            [$row['account_number'], $row['financial_value_amount'], $row['payment_due_date'], $row['payment_date'],
                $row['billing_account'], $row['is_active'], $row['classification_id'], $row['updated_at']]);
        $this->assertSame('0600', substr(sprintf('%o', fileperms($first)), -4), 'an export of prices is readable by others');
        $this->assertSame($audits, AuditEvent::query()->count(), 'the read-only export wrote an audit row');

        // A change moves the digest: the stable one above is not a constant.
        StarlinkAccount::query()->where('account_number', '1301')->first()->forceFill(['kit_number' => 'KIT-X'])->saveQuietly();
        $third = json_decode((string) file_get_contents($this->exportInventory('third.json')), true, 512, JSON_THROW_ON_ERROR);
        $this->assertNotSame($a['sha256'], $third['sha256']);
    }

    public function test_a_list_export_names_the_numbers_levant_does_not_hold(): void
    {
        $this->account('1300');
        $this->account('1301');
        $text = $this->inventoryPath('numbers.txt');
        file_put_contents($text, "# the batch\n1300\n\n9999\n");
        $ledger = $this->writeLedger([['1301', '2026-11-20T12:30:00+03:00', []], ['9999', '2026-11-20T12:30:00+03:00', []]]);

        $fromText = json_decode((string) file_get_contents($this->exportInventory('text.json', $text)), true, 512, JSON_THROW_ON_ERROR);
        $fromLedger = json_decode((string) file_get_contents($this->exportInventory('from-ledger.json', $ledger)), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame(['list', 2, ['9999'], ['1300']], [$fromText['scope'], $fromText['requested'], $fromText['missing_account_numbers'], array_column($fromText['rows'], 'account_number')]);
        $this->assertSame([['9999'], ['1301']], [$fromLedger['missing_account_numbers'], array_column($fromLedger['rows'], 'account_number')]);
    }

    public function test_the_export_never_writes_over_a_file(): void
    {
        $this->account('1300');
        $out = $this->inventoryPath('taken.json');
        file_put_contents($out, 'begin export');

        $this->assertSame(1, Artisan::call('accounts:inventory-export', ['--out' => $out]));
        $this->assertSame('begin export', file_get_contents($out));
    }

    public function test_an_export_edited_after_it_was_written_is_refused(): void
    {
        $this->account('1300', ['account_name' => 'REAL']);
        $begin = $this->exportInventory('begin.json');
        $end = $this->exportInventory('end.json');
        $ledger = $this->writeLedger([['1300', '2026-11-20T12:30:00+03:00', []]]);
        // The control: untouched, the pair is accepted.
        $this->drift($ledger, ['--begin-export' => $begin, '--end-export' => $end]);

        $document = json_decode((string) file_get_contents($end), true, 512, JSON_THROW_ON_ERROR);
        $document['rows'][0]['account_name'] = 'EDITED';
        file_put_contents($end, json_encode($document, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));

        $this->assertStringContainsString('inventory_export_digest_mismatch', $this->driftRefusal($ledger, ['--begin-export' => $begin, '--end-export' => $end]));
        $this->assertStringContainsString('exports_need_both', $this->driftRefusal($ledger, ['--begin-export' => $begin]));

        // An export of version 1 holds fewer columns: compared with a current
        // one, every column it lacks would read as changed. Refused, intact.
        $old = json_decode((string) file_get_contents($begin), true, 512, JSON_THROW_ON_ERROR);
        $old['version'] = 1;
        $old['rows'] = array_map(static fn (array $row): array => array_intersect_key($row, array_flip(['id', 'account_number', 'account_name'])), $old['rows']);
        $old['sha256'] = InventorySnapshot::digest($old['rows']);
        file_put_contents($end, json_encode($old, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        $this->assertStringContainsString('inventory_export_unreadable', $this->driftRefusal($ledger, ['--begin-export' => $begin, '--end-export' => $end]));
    }

    public function test_the_field_diff_names_what_wrote_each_field(): void
    {
        $this->account('1300', ['account_name' => 'OLD']);
        $before = $this->account('1310', ['account_name' => 'OLD']);
        $after = $this->account('1320', ['account_name' => 'OLD', 'billing_account' => 'bg.2']);
        $this->account('1330', ['kit_number' => 'KIT-OLD']);
        $deleted = $this->account('1340');
        $this->account('1360', ['payment_date' => '15', 'payment_due_date' => '2026-10-15']);
        app(PlatformPermissionService::class)->bootstrapGrant($this->admin, PlatformPermissionService::ACCOUNTS_DELETE, new GrantExplicitPermissionCommand);
        $workbook = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_admin' => true]);
        (new UserScopeGrant)->forceFill(['user_id' => $workbook->id, 'classification_id' => $this->company->id, 'granted_at' => now()])->save();

        $this->travelTo(CarbonImmutable::parse('2026-11-20 08:30:00', 'UTC'));
        $begin = $this->exportInventory('begin.json');

        $this->travelTo(CarbonImmutable::parse('2026-11-20 09:00:00', 'UTC'));
        $operation = (string) Str::uuid();
        $this->assertTrue($this->sync($this->hermes, $this->snapshot([
            'client_operation_id' => $operation, 'observed_at' => '2026-11-20T08:59:50Z',
        ]))->applied);
        app(UnifiedAccountService::class)->update($this->admin, $before, ['account_name' => 'EDITED BEFORE']);

        $this->travelTo(CarbonImmutable::parse('2026-11-20 09:40:00', 'UTC'));
        app(UnifiedAccountService::class)->update($this->admin, $after, ['account_name' => 'EDITED AFTER', 'billing_account' => 'bg.15']);
        app(ExcelAccountSyncService::class)->sync($workbook->fresh(), [['row' => 2, 'account_number' => '1330', 'kit_number' => 'KIT-NEW']]);
        app(UnifiedAccountService::class)->delete($this->admin->fresh(), $deleted);
        app(CurrentMonthDueDateRefresher::class)->refresh(CarbonImmutable::now());
        $this->account('1350');

        $this->travelTo(CarbonImmutable::parse('2026-11-20 10:00:00', 'UTC'));
        $end = $this->exportInventory('end.json');

        $scan = '2026-11-20T12:30:00+03:00';
        $report = $this->drift($this->writeLedger([
            ['1300', $scan, [$operation]], ['1310', $scan, []], ['1320', $scan, []], ['1330', $scan, []], ['1340', $scan, []],
            ['1360', $scan, []],
        ], $this->hermes->id), ['--begin-export' => $begin, '--end-export' => $end]);

        // This said `hermes_sync`, certain, until the value-proof rule. A
        // sync's run and audit row name the columns it changed and never the
        // values, so nothing proves the end values are the ones it wrote: a
        // write that leaves updated_at still could have followed it. Still
        // unchanged after its scan — but no longer called so with certainty
        // (the 09:40 workbook batch and rollover were already a second reason).
        $worker = $this->accountIn($report, '1300');
        $this->assertSame(['unchanged_after_scan', false, ['global_event_after_scan', 'field_value_unproven']], [$worker['status'], $worker['certain'], $worker['uncertain_because']]);
        $this->assertNotSame([], $worker['field_diff']['fields']);
        $this->assertSame(['hermes_sync_unproven'], array_values(array_unique(array_column($worker['field_diff']['fields'], 'class'))));
        $this->assertSame(['no_recorded_value'], array_values(array_unique(array_column($worker['field_diff']['fields'], 'reason'))));

        // Likewise `changed_before_scan`: the web edit keeps the name it
        // replaced, not the one it wrote.
        $this->assertSame(['unchanged_after_scan', false], [$this->accountIn($report, '1310')['status'], $this->accountIn($report, '1310')['certain']]);
        $this->assertSame([['account_name', 'changed_before_scan_unproven', 'OLD', 'EDITED BEFORE']], array_map(
            static fn (array $f): array => [$f['field'], $f['class'], $f['before'], $f['after']],
            $this->accountIn($report, '1310')['field_diff']['fields'],
        ));

        $edited = $this->accountIn($report, '1320');
        $this->assertSame('changed_after_scan', $edited['status']);
        $fields = collect($edited['field_diff']['fields'])->keyBy('field');
        $this->assertSame(['changed_after_scan', 'OLD', 'EDITED AFTER'], [$fields['account_name']['class'], $fields['account_name']['before'], $fields['account_name']['after']]);
        $this->assertSame('web_edit', $fields['account_name']['by'][0]['path']);
        // A sensitive column says it changed, and keeps its values in the exports.
        $this->assertSame('changed_after_scan', $fields['billing_account']['class']);
        $this->assertTrue($fields['billing_account']['values_withheld']);
        $this->assertArrayNotHasKey('before', $fields['billing_account']);
        $this->assertArrayNotHasKey('after', $fields['billing_account']);
        $price = collect($worker['field_diff']['fields'])->firstWhere('field', 'financial_value_amount');
        $this->assertSame(['hermes_sync_unproven', true], [$price['class'], $price['values_withheld']]);
        $this->assertArrayNotHasKey('after', $price);

        $excel = $this->accountIn($report, '1330');
        $this->assertSame('unattributed', $excel['status']);
        $excelEvent = collect($report['global_events'])->firstWhere('action', 'excel_sync.batch_applied')['audit_event_id'];
        $this->assertSame([['kit_number', 'unattributed', [$excelEvent]]], array_map(
            static fn (array $f): array => [$f['field'], $f['class'], $f['possible_global_events']],
            $excel['field_diff']['fields'],
        ));

        // The rollover moved no updated_at: only the exports see it, and the
        // account is not called unchanged. Both unnamed writers of that hour
        // are candidates: the workbook batch could have written any column.
        $rolled = $this->accountIn($report, '1360');
        $rollover = collect($report['global_events'])->firstWhere('action', CurrentMonthDueDateRefresher::AUDIT_ACTION)['audit_event_id'];
        $workbookBatch = collect($report['global_events'])->firstWhere('action', 'excel_sync.batch_applied')['audit_event_id'];
        $this->assertNull($rolled['unattributed_change']);
        $this->assertSame('unattributed', $rolled['status']);
        $this->assertSame([['payment_due_date', 'unattributed', '2026-10-15', '2026-11-15', [$workbookBatch, $rollover]]], array_map(
            static fn (array $f): array => [$f['field'], $f['class'], $f['before'], $f['after'], $f['possible_global_events']],
            $rolled['field_diff']['fields'],
        ));

        $gone = $this->accountIn($report, '1340');
        $this->assertSame('changed_after_scan', $gone['status']);
        $this->assertContains('web_delete', $this->pathsOf($gone));
        $this->assertSame('begin_export_only', $gone['field_diff']['presence']);

        $this->assertSame(['1340'], array_column($report['only_in_begin_export'], 'account_number'));
        $this->assertSame(['1350'], array_column($report['only_in_end_export'], 'account_number'));
        $this->assertSame(['2', '1', '2', '1'], array_map('strval', [
            $report['totals']['unattributed'], $report['totals']['only_in_end_export'],
            $report['totals']['unchanged_after_scan'], $report['totals']['only_in_begin_export'],
        ]));
    }

    public function test_a_staff_edit_after_the_scan_outranks_the_workers_sync_of_the_same_field(): void
    {
        $account = $this->account('1300', ['account_name' => 'OLD']);
        $begin = $this->exportInventory('begin.json');
        $this->travelTo(CarbonImmutable::parse('2026-11-20 09:00:00', 'UTC'));
        $operation = (string) Str::uuid();
        $this->sync($this->hermes, $this->snapshot(['client_operation_id' => $operation, 'observed_at' => '2026-11-20T08:59:50Z']));
        $this->travelTo(CarbonImmutable::parse('2026-11-20 09:40:00', 'UTC'));
        app(UnifiedAccountService::class)->update($this->admin, $account->fresh(), ['account_name' => 'STAFF NAME']);
        $end = $this->exportInventory('end.json');

        $result = $this->accountIn($this->drift(
            $this->writeLedger([['1300', '2026-11-20T12:30:00+03:00', [$operation]]], $this->hermes->id),
            ['--begin-export' => $begin, '--end-export' => $end],
        ), '1300');

        $fields = collect($result['field_diff']['fields'])->keyBy('field');
        // Both wrote the name; the value that stands is the one written after the scan.
        $this->assertSame(['changed_after_scan', 'web_edit', 'STAFF NAME'], [$fields['account_name']['class'], $fields['account_name']['by'][0]['path'], $fields['account_name']['after']]);
        // `hermes_sync` before the value-proof rule: only the sync touched the
        // serial, and it recorded the column's name, not the serial it wrote.
        $this->assertSame(['hermes_sync_unproven', self::SERIAL], [$fields['serial_number']['class'], $fields['serial_number']['after']]);
        $this->assertSame('changed_after_scan', $result['status']);
    }

    public function test_every_operational_column_is_compared_and_the_gated_ones_keep_their_values(): void
    {
        $this->account('1300', ['notes' => 'NOTE BEFORE', 'ownership_type' => 'company', 'financial_status' => '130', 'ameen_code' => 'A-1',
            'package' => '100gb', 'type' => 'legacy', 'allocation_status' => 'disabled', 'inventory_service_status' => 'فعال']);
        $this->account('1301');
        $begin = $this->exportInventory('begin.json');
        $this->travelTo(CarbonImmutable::parse('2026-11-20 09:40:00', 'UTC'));
        // Untraced, and updated_at left alone: only the exports can see it.
        DB::table('starlink_accounts')->where('account_number', '1300')->update([
            'notes' => 'NOTE AFTER', 'ownership_type' => 'customer', 'availability_status' => 'unavailable',
            'device_type' => 'mini', 'type' => 'new', 'financial_status' => 'مجاني', 'ameen_code' => 'A-2', 'package' => 'unlimited',
            'allocation_status' => 'available', 'inventory_service_status' => 'جاهز للتفعيل',
            'pending_classification_name' => 'شركة قديمة', 'pending_entity_name' => 'جهة قديمة', 'pending_distribution_place_name' => 'مكان قديم',
        ]);
        $end = $this->exportInventory('end.json');

        $report = $this->drift($this->writeLedger([['1300', '2026-11-20T12:30:00+03:00', []], ['1301', '2026-11-20T12:30:00+03:00', []]]),
            ['--begin-export' => $begin, '--end-export' => $end]);

        $fields = collect($this->accountIn($report, '1300')['field_diff']['fields'])->keyBy('field');
        $this->assertSame([
            'type', 'device_type', 'availability_status', 'ownership_type', 'notes', 'financial_status', 'ameen_code', 'package',
            'pending_classification_name', 'pending_entity_name', 'pending_distribution_place_name',
            'allocation_status', 'inventory_service_status',
        ], $fields->keys()->all(), 'an operational column moved between the exports and the report did not see it');
        $this->assertSame('unattributed', $this->accountIn($report, '1300')['status']);
        $this->assertSame(['unchanged_after_scan', []], [$this->accountIn($report, '1301')['status'], $this->accountIn($report, '1301')['field_diff']['fields']]);

        // The financial columns and the notes stay in the exports, as the
        // price and the mailbox already did.
        foreach (['notes', 'financial_status', 'ameen_code'] as $gated) {
            $this->assertTrue($fields[$gated]['values_withheld'] ?? false, "{$gated}'s values reached the report");
            $this->assertArrayNotHasKey('before', $fields[$gated]);
            $this->assertArrayNotHasKey('after', $fields[$gated]);
        }
        $this->assertSame(['standard', 'mini'], [$fields['device_type']['before'], $fields['device_type']['after']]);
        $written = json_encode($report, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        foreach (['NOTE BEFORE', 'NOTE AFTER', 'A-1', 'A-2', 'مجاني'] as $value) {
            $this->assertStringNotContainsString($value, $written, "the report carries a gated value: {$value}");
        }
        $this->assertStringContainsString('NOTE AFTER', (string) file_get_contents($end), 'the end export is the artifact that carries them');
    }

    public function test_notes_and_availability_written_before_the_scan_are_proven_and_quiet(): void
    {
        // The control for the test above: the same columns through their own
        // writers, which record what they replaced and what they wrote.
        $account = $this->account('1300', ['notes' => 'NOTE BEFORE', 'availability_status' => 'available']);
        $begin = $this->exportInventory('begin.json');
        $this->travelTo(CarbonImmutable::parse('2026-11-20 09:10:00', 'UTC'));
        $accounts = app(UnifiedAccountService::class);
        $accounts->setNotes($this->admin, $account, 'NOTE AFTER');
        $accounts->setAvailability($this->admin, $account->fresh(), AvailabilityStatus::Unavailable);
        $this->travelTo(CarbonImmutable::parse('2026-11-20 10:00:00', 'UTC'));
        $end = $this->exportInventory('end.json');

        $result = $this->accountIn($this->drift($this->writeLedger([['1300', '2026-11-20T12:30:00+03:00', []]]),
            ['--begin-export' => $begin, '--end-export' => $end]), '1300');

        $fields = collect($result['field_diff']['fields'])->keyBy('field');
        $this->assertSame(['availability_status', 'notes'], $fields->keys()->all());
        $this->assertSame(['changed_before_scan', 'changed_before_scan'], [$fields['availability_status']['class'], $fields['notes']['class']]);
        $this->assertSame(['available', 'unavailable'], [$fields['availability_status']['before'], $fields['availability_status']['after']]);
        $this->assertSame([true, 'web_notes'], [$fields['notes']['values_withheld'], $fields['notes']['by'][0]['path']]);
        $this->assertSame(['unchanged_after_scan', true, []], [$result['status'], $result['certain'], $result['uncertain_because']]);
    }

    public function test_every_writer_that_records_its_values_is_proven_before_the_scan(): void
    {
        // One account per writer whose record keeps what it wrote, each
        // driven through the writer itself. Proven, the account stays quiet.
        $hundred = CommercialPlan::forceCreate(['key' => 'legacy-100gb', 'name_ar' => '100', 'configuration_kind' => 'fixed', 'status' => 'active']);
        $unlimited = CommercialPlan::forceCreate(['key' => 'legacy-unlimited', 'name_ar' => 'unlimited', 'configuration_kind' => 'fixed', 'status' => 'active']);
        $price = static fn (CommercialPlan $plan, int $sell): CommercialPlanPrice => CommercialPlanPrice::create(['commercial_plan_id' => $plan->id,
            'currency' => 'USD', 'minor_unit_exponent' => 2, 'sell_price_minor' => $sell, 'supplier_price_minor' => 5000,
            'billing_cycle' => 'monthly', 'effective_from' => now()->subDay()]);
        [$hundredPrice, $unlimitedPrice] = [$price($hundred, 6500), $price($unlimited, 13000)];
        $planned = $this->account('1301', ['commercial_plan_id' => $hundred->id, 'commercial_plan_price_id' => $hundredPrice->id]);
        $billed = $this->account('1302');
        $moved = $this->account('1303', ['pending_classification_name' => 'شركة قديمة']);
        $detached = $this->account('1304', ['pending_entity_name' => 'جهة قديمة']);
        $elsewhere = new DistributionPlace;
        $elsewhere->forceFill(['entity_id' => $this->branch->id, 'name' => 'مكان آخر'])->save();
        app(PlatformPermissionService::class)->bootstrapGrant($this->admin, PlatformPermissionService::PLANS_MANAGE, new GrantExplicitPermissionCommand);
        $begin = $this->exportInventory('begin.json');

        $this->travelTo(CarbonImmutable::parse('2026-11-20 09:10:00', 'UTC'));
        app(AccountCommercialPlanChange::class)->apply($this->admin->fresh(), $planned->id, $unlimited->id, $unlimitedPrice->id, [
            'commercial_plan_id' => $hundred->id, 'commercial_plan_price_id' => $hundredPrice->id, 'commercial_price_quote_id' => null,
        ]);
        $allocator = app(BillingAccountAllocator::class);
        $held = $allocator->reserve($this->admin, $billed, 2);
        $allocator->commit($this->admin, $held->reservation, $billed->fresh());
        $accounts = app(UnifiedAccountService::class);
        $accounts->changeLocation($this->admin, $moved, $this->company->id, $this->branch->id, $elsewhere->id);
        $accounts->clearLocation($this->admin, $detached);
        $this->travelTo(CarbonImmutable::parse('2026-11-20 10:00:00', 'UTC'));
        $end = $this->exportInventory('end.json');

        $scan = '2026-11-20T12:30:00+03:00';
        $report = $this->drift($this->writeLedger([['1301', $scan, []], ['1302', $scan, []], ['1303', $scan, []], ['1304', $scan, []]]),
            ['--begin-export' => $begin, '--end-export' => $end]);

        $expected = [
            '1301' => ['commercial_plan_id', 'commercial_plan_price_id'],
            '1302' => ['billing_account'],
            '1303' => ['distribution_place_id', 'pending_classification_name'],
            '1304' => ['classification_id', 'entity_id', 'distribution_place_id', 'pending_entity_name'],
        ];
        foreach ($expected as $number => $columns) {
            $result = $this->accountIn($report, (string) $number);
            $classes = array_column($result['field_diff']['fields'], 'class', 'field');
            $this->assertSame(array_fill_keys($columns, 'changed_before_scan'), $classes, "{$number}: ".json_encode($result['field_diff']['fields']));
            $this->assertSame(['unchanged_after_scan', true], [$result['status'], $result['certain']], (string) $number);
        }
    }

    public function test_the_table_prints_field_names_never_values(): void
    {
        $account = $this->account('1320', ['account_name' => 'CUSTOMER BEFORE', 'billing_account' => 'bg.2.01', 'financial_value_amount' => '65']);
        $begin = $this->exportInventory('begin.json');
        $this->travelTo(CarbonImmutable::parse('2026-11-20 09:40:00', 'UTC'));
        app(UnifiedAccountService::class)->update($this->admin, $account, ['account_name' => 'CUSTOMER AFTER', 'billing_account' => 'bg.15.03']);
        $end = $this->exportInventory('end.json');

        $exit = Artisan::call('accounts:inventory-drift', [
            '--ledger' => $this->writeLedger([['1320', '2026-11-20T12:30:00+03:00', []]]),
            '--begin-export' => $begin, '--end-export' => $end,
        ]);
        $output = Artisan::output();

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('1320', $output);
        $this->assertStringContainsString('changed_after_scan', $output);
        $this->assertStringContainsString('billing_account:changed_after_scan', $output);
        foreach (['65.00', 'bg.2.01', 'bg.15.03', 'CUSTOMER BEFORE', 'CUSTOMER AFTER'] as $value) {
            $this->assertStringNotContainsString($value, $output, "the table printed a value: {$value}");
        }
    }

    /** @param array<string,mixed> $attributes */
    protected function account(string $number, array $attributes = []): StarlinkAccount
    {
        $account = StarlinkAccount::createWithNumber(['account_number' => $number, 'type' => 'legacy']);
        $account->forceFill($attributes + [
            'device_type' => 'standard',
            'service_status' => 'فعال',
            'classification_id' => $this->company->id,
            'entity_id' => $this->branch->id,
            'distribution_place_id' => $this->place->id,
        ])->saveQuietly();

        return $account->fresh();
    }
}
