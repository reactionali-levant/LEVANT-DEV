<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Modules\Accounts\Console\Commands\RefreshCurrentDueDatesCommand;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\DueDates\CurrentMonthDueDateRefresher;
use App\Platform\Audit\AuditEvent;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * `accounts:refresh-current-due-dates`: what it says, what it writes, and when
 * the scheduler runs it.
 */
final class RefreshCurrentDueDatesCommandTest extends TestCase
{
    use RefreshDatabase;

    private const COMMAND = 'accounts:refresh-current-due-dates';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-11-03 09:00:00', (string) config('app.timezone')));

        $this->account('101', '15', '2026-10-15');
        $this->account('102', '15', '2026-10-15');
        $this->account('103', '31', '2026-11-30');
        $this->account('104', null, '2026-10-01');
        $this->account('105', '2026-10-15', '2026-10-15');
    }

    public function test_a_dry_run_counts_and_writes_nothing(): void
    {
        $this->artisan(self::COMMAND, ['--dry-run' => true])
            ->expectsOutputToContain('payment_due_date: dry run for 2026-11')
            ->expectsOutputToContain('examined: 5')
            ->expectsOutputToContain('valid billing day: 3')
            ->expectsOutputToContain('would change: 2')
            ->expectsOutputToContain('already current: 1')
            ->expectsOutputToContain('skipped, no billing day: 1')
            ->expectsOutputToContain('skipped, unreadable billing day: 1')
            ->expectsOutputToContain('account 105: payment_date «2026-10-15»')
            ->assertSuccessful();

        $this->assertSame(['2026-10-15', '2026-10-15', '2026-11-30', '2026-10-01', '2026-10-15'], $this->dues());
        $this->assertSame(0, AuditEvent::query()->where('action', CurrentMonthDueDateRefresher::AUDIT_ACTION)->count());
    }

    /** Unreadable rows are reported and the command still succeeds — they block nothing. */
    public function test_a_run_counts_reports_and_succeeds_beside_unreadable_rows(): void
    {
        $this->artisan(self::COMMAND)
            ->expectsOutputToContain('payment_due_date: refreshed for 2026-11')
            ->expectsOutputToContain('changed: 2')
            ->expectsOutputToContain('unchanged: 1')
            ->expectsOutputToContain('skipped, no billing day: 1')
            ->expectsOutputToContain('skipped, unreadable billing day: 1')
            ->assertSuccessful();

        $this->assertSame(['2026-11-15', '2026-11-15', '2026-11-30', '2026-10-01', '2026-10-15'], $this->dues());
        $this->assertSame(1, AuditEvent::query()->where('action', CurrentMonthDueDateRefresher::AUDIT_ACTION)->count());
    }

    public function test_a_second_run_in_the_month_changes_nothing(): void
    {
        $this->artisan(self::COMMAND)->assertSuccessful();
        $this->travelTo(CarbonImmutable::parse('2026-11-04 00:10:00', (string) config('app.timezone')));

        $this->artisan(self::COMMAND)
            ->expectsOutputToContain('changed: 0')
            ->expectsOutputToContain('unchanged: 3')
            ->assertSuccessful();
        $this->assertSame(['2026-11-15', '2026-11-15', '2026-11-30', '2026-10-01', '2026-10-15'], $this->dues());
    }

    /** A broken database is not a skipped row: the command fails, loudly. */
    public function test_a_database_failure_fails_the_command(): void
    {
        Schema::rename('starlink_accounts', 'starlink_accounts_moved');

        $this->expectException(QueryException::class);
        $this->artisan(self::COMMAND)->run();
    }

    // ---- the schedule -----------------------------------------------------------------------

    /**
     * Daily at 00:10 in the APPLICATION timezone, without overlap, on one
     * server — asked of the entry the command defines, on a schedule built in
     * another timezone, so the explicit timezone is what is measured.
     */
    public function test_the_schedule_entry_is_daily_after_local_midnight(): void
    {
        config()->set('app.timezone', 'Asia/Damascus');
        $event = RefreshCurrentDueDatesCommand::schedule(new Schedule('America/New_York'));

        $this->assertSame('10 0 * * *', $event->expression);
        $this->assertSame('Asia/Damascus', $event->timezone);
        $this->assertTrue($event->withoutOverlapping);
        $this->assertTrue($event->onOneServer);

        // Due at ten past midnight in Damascus, not at ten past midnight UTC —
        // checked against fixed instants, not today's date.
        $this->travelTo(CarbonImmutable::parse('2026-11-01 00:10:00', 'Asia/Damascus'));
        $this->assertTrue($event->isDue($this->app));
        $this->travelTo(CarbonImmutable::parse('2026-11-01 00:10:00', 'UTC'));
        $this->assertFalse($event->isDue($this->app));
    }

    /** And it is that entry the application actually registers. */
    public function test_the_application_schedules_it_once(): void
    {
        $events = array_values(array_filter(
            $this->app->make(Schedule::class)->events(),
            fn (Event $event): bool => str_contains((string) $event->command, self::COMMAND),
        ));

        $this->assertCount(1, $events);
        $this->assertSame('10 0 * * *', $events[0]->expression);
        $this->assertSame((string) config('app.timezone'), $events[0]->timezone);
        $this->assertTrue($events[0]->withoutOverlapping);
        $this->assertTrue($events[0]->onOneServer);
        $this->assertStringNotContainsString('--dry-run', (string) $events[0]->command);
    }

    private function account(string $number, ?string $day, ?string $due): void
    {
        $account = StarlinkAccount::createWithNumber(['account_number' => $number]);
        $account->forceFill(['device_type' => 'standard', 'payment_date' => $day, 'payment_due_date' => $due])->saveQuietly();
    }

    /** @return list<?string> due dates in account-number order */
    private function dues(): array
    {
        return DB::table('starlink_accounts')->orderBy('account_number')->pluck('payment_due_date')
            ->map(fn ($due): ?string => $due === null ? null : substr((string) $due, 0, 10))->all();
    }
}
