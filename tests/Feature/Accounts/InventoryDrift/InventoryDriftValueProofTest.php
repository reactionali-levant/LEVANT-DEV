<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts\InventoryDrift;

use App\Models\User;
use App\Modules\Accounts\Enums\ServiceStatus;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\UnifiedAccountService;
use App\Platform\Audit\AuditLogger;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\RunsInventoryDrift;
use Tests\Feature\Concerns\SyncsProviderSnapshots;
use Tests\TestCase;

/**
 * What a trace proves about the value the end export holds.
 *
 * A trace says a path MAY have written a column. That is not proof that the
 * value standing at the end of the batch is the one it wrote: a write that
 * keeps `updated_at` still and is audited nowhere can follow it. Only a trace
 * that recorded the value it wrote proves the chain.
 *
 *     08:30  begin export
 *     09:00  the worker's scan sync (its scan finishes at 09:30)
 *     09:10  a member of staff's edit, before the scan
 *     09:40  an untraced write that leaves updated_at as it was
 *     10:00  end export
 *     10:30  writes after the end export
 */
final class InventoryDriftValueProofTest extends TestCase
{
    use RefreshDatabase;
    use RunsInventoryDrift;
    use SyncsProviderSnapshots;

    private const SCAN = '2026-11-20T12:30:00+03:00';

    private User $hermes;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-11-20 08:00:00', 'UTC'));
        $this->bindFakeSyncAccess();
        $this->hermes = User::factory()->create(['email' => 'h-a@example.test']);
        $this->admin = User::factory()->admin()->create();
    }

    public function test_an_untraced_write_after_the_workers_sync_is_not_proven_the_workers(): void
    {
        $this->account('1300', ['account_name' => 'OLD']);
        $begin = $this->exportAt('08:30', 'begin.json');
        $operation = $this->workerSyncAt('09:00');
        $this->untracedWriteAt('09:40', '1300', ['account_name' => 'BY HAND']);
        $end = $this->exportAt('10:00', 'end.json');

        $account = $this->driftOf('1300', [$operation], $begin, $end);

        // The sync wrote the name and recorded only that it did, not what it
        // wrote: the end value is not proven to be the sync's.
        $name = $this->field($account, 'account_name');
        $this->assertSame(['unchanged_after_scan', false, 'hermes_sync_unproven', 'OLD', 'BY HAND'],
            [$account['status'], $account['certain'], $name['class'], $name['before'], $name['after']],
            'an untraced write was called the worker\'s, with certainty');
        $this->assertSame('no_recorded_value', $name['reason']);
        $this->assertSame([true], array_values(array_unique(array_column($name['by'], 'is_hermes'))));
        $this->assertSame(['field_value_unproven'], $account['uncertain_because']);
    }

    public function test_an_untraced_write_the_recorded_value_contradicts_is_unattributed(): void
    {
        $this->account('1300', ['account_name' => 'OLD']);
        $begin = $this->exportAt('08:30', 'begin.json');
        $operation = $this->workerSyncAt('09:00');
        $this->assertSame(ServiceStatus::Active->value, StarlinkAccount::query()->value('service_status'));
        $this->untracedWriteAt('09:40', '1300', ['service_status' => ServiceStatus::Blocked->value]);
        $end = $this->exportAt('10:00', 'end.json');

        $account = $this->driftOf('1300', [$operation], $begin, $end);

        // The sync's status transition recorded what it wrote, and the end
        // export holds something else: somebody wrote it afterwards, untraced.
        $status = $this->field($account, 'service_status');
        $this->assertSame(['unattributed', 'unattributed'], [$account['status'], $status['class']]);
        $this->assertSame('value_differs_from_last_write', $status['reason']);
    }

    public function test_a_proven_value_chain_of_the_workers_sync_stays_confident(): void
    {
        // The control for the two tests above: the same sync, nothing after
        // it. A column whose written value the sync recorded is proven, and a
        // batch where that is all that moved is not made noisy.
        $this->accountInStepButItsStatus();
        $begin = $this->exportAt('08:30', 'begin.json');
        $operation = $this->workerSyncAt('09:00');
        $end = $this->exportAt('10:00', 'end.json');

        $account = $this->driftOf('1300', [$operation], $begin, $end);

        $this->assertSame([['service_status', 'hermes_sync', ServiceStatus::Suspended->value, ServiceStatus::Active->value]], array_map(
            static fn (array $f): array => [$f['field'], $f['class'], $f['before'], $f['after']],
            $account['field_diff']['fields'],
        ));
        $this->assertSame('unchanged_after_scan', $account['status']);
        $this->assertTrue($account['certain']);
        $this->assertSame([], $account['uncertain_because']);
    }

    public function test_a_write_that_replaced_another_value_than_the_batch_began_with_is_not_proven(): void
    {
        // The sync's transition records the status it replaced, and here that
        // is not the status the begin export holds: something wrote the
        // account between the export and the sync, untraced. The end value is
        // the sync's; the chain under it is broken.
        $this->accountInStepButItsStatus();
        $begin = $this->exportAt('08:30', 'begin.json');
        $this->untracedWriteAt('08:45', '1300', ['service_status' => ServiceStatus::Blocked->value]);
        $operation = $this->workerSyncAt('09:00');
        $end = $this->exportAt('10:00', 'end.json');

        $account = $this->driftOf('1300', [$operation], $begin, $end);

        $status = $this->field($account, 'service_status');
        $this->assertSame(['hermes_sync_unproven', 'value_chain_broken', ServiceStatus::Suspended->value, ServiceStatus::Active->value],
            [$status['class'], $status['reason'], $status['before'], $status['after']]);
        $this->assertSame([false, ['field_value_unproven']], [$account['certain'], $account['uncertain_because']]);
    }

    public function test_a_trace_after_the_end_export_explains_nothing_in_it(): void
    {
        $this->account('1300', ['account_name' => 'OLD']);
        $staffAccount = $this->account('1301', ['account_name' => 'OLD']);
        $begin = $this->exportAt('08:30', 'begin.json');
        $this->untracedWriteAt('09:40', '1300', ['account_name' => 'BY HAND']);
        $this->untracedWriteAt('09:40', '1301', ['account_name' => 'BY HAND']);
        $end = $this->exportAt('10:00', 'end.json');

        $this->travelTo(CarbonImmutable::parse('2026-11-20 10:30:00', 'UTC'));
        $operation = (string) Str::uuid();
        $this->assertTrue($this->sync($this->hermes, $this->snapshot(['client_operation_id' => $operation, 'observed_at' => '2026-11-20T10:29:50Z']))->applied);
        app(UnifiedAccountService::class)->update($this->admin, $staffAccount->fresh(), ['account_name' => 'STAFF LATER']);
        // A workbook batch — a write that names no account — after the end export, too.
        app(AuditLogger::class)->success('accounts', 'excel_sync.batch_applied', $this->admin, ['synced' => 3]);

        $report = $this->drift($this->writeLedger([['1300', self::SCAN, [$operation]], ['1301', self::SCAN, []]], $this->hermes->id),
            ['--begin-export' => $begin, '--end-export' => $end]);

        // Both differences were in the end export before either trace existed.
        foreach (['1300', '1301'] as $number) {
            $account = $this->accountIn($report, $number);
            $name = $this->field($account, 'account_name');
            $this->assertSame(['unattributed', 'unattributed', []], [$account['status'], $name['class'], $name['by']], "{$number}: a trace after the end export explained it");
            $this->assertSame([], $name['possible_global_events'], "{$number}: a batch after the end export was offered as its writer");
        }
    }

    public function test_a_staff_change_before_the_scan_is_proven_only_by_its_recorded_value(): void
    {
        $edited = $this->account('1310', ['account_name' => 'OLD']);
        $moved = $this->account('1311', ['service_status' => ServiceStatus::Active->value]);
        $proven = $this->account('1312', ['service_status' => ServiceStatus::Active->value]);
        $begin = $this->exportAt('08:30', 'begin.json');

        $this->travelTo(CarbonImmutable::parse('2026-11-20 09:10:00', 'UTC'));
        app(UnifiedAccountService::class)->update($this->admin, $edited, ['account_name' => 'EDITED BEFORE']);
        app(UnifiedAccountService::class)->setServiceStatus($this->admin, $moved, ServiceStatus::Suspended->value);
        app(UnifiedAccountService::class)->setServiceStatus($this->admin, $proven, ServiceStatus::Suspended->value);
        $this->untracedWriteAt('09:40', '1310', ['account_name' => 'BY HAND']);
        $this->untracedWriteAt('09:40', '1311', ['service_status' => ServiceStatus::Blocked->value]);
        $end = $this->exportAt('10:00', 'end.json');

        $report = $this->drift($this->writeLedger([['1310', self::SCAN, []], ['1311', self::SCAN, []], ['1312', self::SCAN, []]], $this->hermes->id),
            ['--begin-export' => $begin, '--end-export' => $end]);

        // The web edit records the name it replaced, not the one it wrote.
        $unproven = $this->accountIn($report, '1310');
        $this->assertSame('changed_before_scan_unproven', $this->field($unproven, 'account_name')['class']);
        $this->assertSame(['unchanged_after_scan', false], [$unproven['status'], $unproven['certain']]);

        $contradicted = $this->accountIn($report, '1311');
        $this->assertSame('unattributed', $this->field($contradicted, 'service_status')['class']);
        $this->assertSame('unattributed', $contradicted['status']);

        // The control: the transition recorded the status it wrote, and it stands.
        $control = $this->accountIn($report, '1312');
        $this->assertSame('changed_before_scan', $this->field($control, 'service_status')['class']);
        $this->assertSame(['unchanged_after_scan', true], [$control['status'], $control['certain']]);
        $this->assertSame([1, 1, 1], [$report['totals']['uncertain'], $report['totals']['with_unproven_fields'], $report['totals']['unattributed']]);
    }

    private function exportAt(string $time, string $name): string
    {
        $this->travelTo(CarbonImmutable::parse("2026-11-20 {$time}:00", 'UTC'));

        return $this->exportInventory($name);
    }

    /** The default line, synced live; returns its operation id. */
    private function workerSyncAt(string $time, ?User $actor = null): string
    {
        $this->travelTo(CarbonImmutable::parse("2026-11-20 {$time}:00", 'UTC'));
        $operation = (string) Str::uuid();
        $this->assertTrue($this->sync($actor ?? $this->hermes, $this->snapshot([
            'client_operation_id' => $operation,
            'observed_at' => CarbonImmutable::now()->subSeconds(10)->utc()->format('Y-m-d\\TH:i:s\\Z'),
        ]))->applied);

        return $operation;
    }

    /**
     * The way the due-date rollover writes: one UPDATE, `updated_at` left
     * alone, no audit row — so no trace and no stamp to see it by.
     *
     * @param  array<string,mixed>  $columns
     */
    private function untracedWriteAt(string $time, string $number, array $columns): void
    {
        $this->travelTo(CarbonImmutable::parse("2026-11-20 {$time}:00", 'UTC'));
        $stamp = DB::table('starlink_accounts')->where('account_number', $number)->value('updated_at');
        $this->assertSame(1, DB::table('starlink_accounts')->where('account_number', $number)->update($columns));
        $this->assertSame($stamp, DB::table('starlink_accounts')->where('account_number', $number)->value('updated_at'));
    }

    /**
     * Account 1300 as the default line reads it — synced by somebody else
     * before the batch — but for its status, set aside untraced: the
     * worker's sync then writes the status alone, through a transition that
     * records what it wrote.
     */
    private function accountInStepButItsStatus(): void
    {
        $this->account('1300', ['account_name' => 'OLD']);
        $this->workerSyncAt('08:10', User::factory()->create(['email' => 'staff@example.test']));
        DB::table('starlink_accounts')->where('account_number', '1300')->update(['service_status' => ServiceStatus::Suspended->value]);
    }

    /**
     * @param  list<string>  $operations
     * @return array<string,mixed>
     */
    private function driftOf(string $number, array $operations, string $begin, string $end): array
    {
        return $this->accountIn($this->drift(
            $this->writeLedger([[$number, self::SCAN, $operations]], $this->hermes->id),
            ['--begin-export' => $begin, '--end-export' => $end],
        ), $number);
    }

    /** @return array<string,mixed> */
    private function field(array $account, string $column): array
    {
        foreach ($account['field_diff']['fields'] ?? [] as $field) {
            if ($field['field'] === $column) {
                return $field;
            }
        }
        $this->fail("{$column} is not in the field diff of {$account['account_number']}: ".json_encode($account['field_diff']));
    }
}
