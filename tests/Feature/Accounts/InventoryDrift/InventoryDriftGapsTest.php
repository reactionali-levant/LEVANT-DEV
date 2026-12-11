<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts\InventoryDrift;

use App\Models\User;
use App\Modules\Accounts\Enums\DeviceType;
use App\Modules\Accounts\Enums\ServiceStatus;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\Accounts\Services\DueDates\CurrentMonthDueDateRefresher;
use App\Modules\Accounts\Services\ExcelSync\ExcelAccountSyncService;
use App\Modules\Accounts\Services\PendingClassificationService;
use App\Modules\Accounts\Services\UnifiedAccountService;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Console\GrantExplicitPermissionCommand;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\RunsInventoryDrift;
use Tests\TestCase;

/**
 * The writes that leave no per-account trace, and how the report refuses to
 * call such an account unchanged.
 *
 * Two kinds. A write that moves `updated_at` with nothing to explain it — a
 * workbook sync, a direct UPDATE — is `unattributed`. A write that moves
 * nothing — the due-date rollover, the billing backfill — is invisible on the
 * row itself, so the run's own audit row is listed as a global event and
 * every account scanned before it is reported as not known to be unchanged.
 */
final class InventoryDriftGapsTest extends TestCase
{
    use RefreshDatabase;
    use RunsInventoryDrift;

    private CarbonImmutable $scan;

    private Classification $company;

    private Entity $branch;

    private DistributionPlace $place;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-11-20 09:00:00', 'UTC'));
        $this->scan = CarbonImmutable::parse('2026-11-20 09:30:00', 'UTC');
        $this->company = Classification::create(['name' => 'شركة الشام']);
        $this->branch = new Entity;
        $this->branch->forceFill(['classification_id' => $this->company->id, 'name' => 'الجهة'])->save();
        $this->place = new DistributionPlace;
        $this->place->forceFill(['entity_id' => $this->branch->id, 'name' => 'المستودع'])->save();
    }

    public function test_an_excel_sync_is_unattributed_and_its_batch_is_a_global_event(): void
    {
        $this->account('109');
        $workbook = $this->workbookUser();
        $this->travelTo($this->scan->addMinutes(10));

        $result = app(ExcelAccountSyncService::class)->sync($workbook, [['row' => 2, 'account_number' => '109', 'kit_number' => 'KIT-FROM-EXCEL']]);
        $this->assertSame(1, $result['synced']);

        $report = $this->drift($this->writeLedger([['109', self::damascus($this->scan), []]]));
        $account = $this->accountIn($report, '109');

        $this->assertSame('unattributed', $account['status']);
        $this->assertSame([], $account['changes'], 'the workbook row left a per-account trace after all');
        $this->assertSame('updated_at_unexplained', $account['unattributed_change']['reason']);
        $this->assertSame($workbook->id, $account['unattributed_change']['updated_by_user_id_hint']);
        $event = collect($report['global_events'])->firstWhere('action', 'excel_sync.batch_applied');
        $this->assertSame(['excel_sync', $workbook->id, true, false], [$event['path'], $event['actor_user_id'], $event['may_affect_accounts'], $event['resolved_per_account']]);
        $this->assertSame([$event['audit_event_id']], $account['global_gaps']);
        $this->assertFalse($account['certain']);
    }

    public function test_a_direct_updated_at_bump_is_unattributed(): void
    {
        $this->account('109');
        $this->travelTo($this->scan->addMinutes(10));
        DB::table('starlink_accounts')->where('account_number', '109')->update(['account_name' => 'BY HAND', 'updated_at' => now()]);

        $account = $this->accountIn($this->drift($this->writeLedger([['109', self::damascus($this->scan), []]])), '109');

        $this->assertSame('unattributed', $account['status']);
        $this->assertNull($account['unattributed_change']['latest_trace_at']);
    }

    public function test_an_audited_edit_does_not_explain_a_later_unaudited_write(): void
    {
        $account = $this->account('109');
        $admin = User::factory()->admin()->create();
        $this->travelTo($this->scan->addMinutes(10));
        app(UnifiedAccountService::class)->update($admin, $account, ['account_name' => 'EDITED']);
        $this->travelTo($this->scan->addHours(2));
        app(ExcelAccountSyncService::class)->sync($this->workbookUser(), [['row' => 2, 'account_number' => '109', 'kit_number' => 'KIT-LATER']]);

        $result = $this->accountIn($this->drift($this->writeLedger([['109', self::damascus($this->scan), []]])), '109');

        $this->assertSame('unattributed', $result['status'], 'the morning edit was taken to explain the afternoon write');
        $this->assertContains('web_edit', $this->pathsOf($result));
        $this->assertSame('2026-11-20T09:40:00Z', $result['unattributed_change']['latest_trace_at']);
    }

    public function test_the_due_date_rollover_is_a_global_gap_and_moves_no_updated_at(): void
    {
        $this->account('109', ['payment_date' => '15', 'payment_due_date' => '2026-10-15']);
        $this->account('110', ['payment_date' => '15', 'payment_due_date' => '2026-10-15']);
        $before = DB::table('starlink_accounts')->where('account_number', '109')->value('updated_at');
        $this->travelTo($this->scan->addMinutes(10));

        $refresh = app(CurrentMonthDueDateRefresher::class)->refresh(CarbonImmutable::now());
        $this->assertSame(2, $refresh->changed);
        $this->assertSame('2026-11-15', substr((string) DB::table('starlink_accounts')->where('account_number', '109')->value('payment_due_date'), 0, 10));
        $this->assertSame($before, DB::table('starlink_accounts')->where('account_number', '109')->value('updated_at'), 'the rollover moved updated_at after all');

        // 110 was scanned after the rollover ran: the gap is behind its scan.
        $report = $this->drift($this->writeLedger([
            ['109', self::damascus($this->scan), []],
            ['110', self::damascus($this->scan->addMinutes(20)), []],
        ]));
        $event = collect($report['global_events'])->firstWhere('action', CurrentMonthDueDateRefresher::AUDIT_ACTION);
        $this->assertSame(['due_date_rollover', ['payment_due_date'], 2, true], [$event['path'], $event['fields'], $event['count'], $event['may_affect_accounts']]);

        $exposed = $this->accountIn($report, '109');
        $this->assertSame('unchanged_after_scan', $exposed['status']);
        $this->assertFalse($exposed['certain'], 'an account the rollover may have rewritten was claimed unchanged with certainty');
        $this->assertSame([$event['audit_event_id']], $exposed['global_gaps']);
        $this->assertTrue($this->accountIn($report, '110')['certain']);
        $this->assertSame(1, $report['totals']['uncertain']);
    }

    public function test_a_rollover_that_changed_nothing_is_listed_and_exposes_nobody(): void
    {
        $this->account('109', ['payment_date' => '15', 'payment_due_date' => '2026-11-15']);
        $this->travelTo($this->scan->addMinutes(10));
        $this->assertSame(0, app(CurrentMonthDueDateRefresher::class)->refresh(CarbonImmutable::now())->changed);

        $report = $this->drift($this->writeLedger([['109', self::damascus($this->scan), []]]));

        $this->assertFalse(collect($report['global_events'])->firstWhere('action', CurrentMonthDueDateRefresher::AUDIT_ACTION)['may_affect_accounts']);
        $this->assertTrue($this->accountIn($report, '109')['certain']);
    }

    public function test_the_billing_backfill_is_a_global_gap(): void
    {
        $this->account('109');
        $this->travelTo($this->scan->addMinutes(10));
        $csv = $this->inventoryPath('billing.csv');
        file_put_contents($csv, "account_number,billing_account\n109,bg.2\n");
        $this->assertSame(0, Artisan::call('accounts:backfill-billing-accounts', ['file' => $csv, '--apply' => true]));
        $this->assertSame('bg.2', StarlinkAccount::query()->where('account_number', '109')->value('billing_account'));

        $report = $this->drift($this->writeLedger([['109', self::damascus($this->scan), []]]));

        $event = collect($report['global_events'])->firstWhere('action', 'billing_account.backfill_applied');
        $this->assertSame(['billing_account_backfill', null, true], [$event['path'], $event['actor_user_id'], $event['may_affect_accounts']]);
        $account = $this->accountIn($report, '109');
        $this->assertSame([$event['audit_event_id']], $account['global_gaps']);
        $this->assertFalse($account['certain']);
    }

    public function test_a_pending_classification_mapping_is_a_global_event_and_its_write_unattributed(): void
    {
        $account = $this->account('109', ['classification_id' => null, 'entity_id' => null, 'distribution_place_id' => null,
            'pending_classification_name' => 'شركة قديمة', 'pending_classification_hash' => str_repeat('a', 64)]);
        $importer = User::factory()->admin()->create();
        app(PlatformPermissionService::class)->bootstrapGrant($importer, PlatformPermissionService::ACCOUNTS_IMPORT, new GrantExplicitPermissionCommand);
        $this->travelTo($this->scan->addMinutes(10));

        $this->assertSame(1, app(PendingClassificationService::class)->map($importer->fresh(), str_repeat('a', 64), $this->company->id)['mapped']);
        $this->assertSame($this->company->id, (int) $account->fresh()->classification_id);

        $report = $this->drift($this->writeLedger([['109', self::damascus($this->scan), []]]));

        $event = collect($report['global_events'])->firstWhere('action', 'accounts.pending_classification_mapped');
        $this->assertSame(['pending_classification_mapping', $importer->id, 1], [$event['path'], $event['actor_user_id'], $event['count']]);
        $result = $this->accountIn($report, '109');
        $this->assertSame('unattributed', $result['status']);
        $this->assertSame([$event['audit_event_id']], $result['global_gaps']);
    }

    /** @param array<string,mixed> $attributes */
    private function account(string $number, array $attributes = []): StarlinkAccount
    {
        $account = StarlinkAccount::createWithNumber(['account_number' => $number]);
        $account->forceFill($attributes + [
            'device_type' => DeviceType::Standard->value,
            'service_status' => ServiceStatus::Active->value,
            'classification_id' => $this->company->id,
            'entity_id' => $this->branch->id,
            'distribution_place_id' => $this->place->id,
        ])->saveQuietly();

        return $account->fresh();
    }

    private function workbookUser(): User
    {
        $user = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_admin' => true]);
        (new UserScopeGrant)->forceFill(['user_id' => $user->id, 'classification_id' => $this->company->id, 'granted_at' => now()])->save();

        return $user->fresh();
    }
}
