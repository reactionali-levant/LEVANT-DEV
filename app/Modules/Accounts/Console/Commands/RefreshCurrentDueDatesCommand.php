<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Console\Commands;

use App\Modules\Accounts\Services\DueDates\CurrentMonthDueDateRefresher;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;

/**
 * Projects every account's billing day into the current month
 * (`CurrentMonthDueDateRefresher`).
 *
 * Scheduled daily, a few minutes after local midnight, rather than on the
 * first of the month: a server that is down for that one minute would leave
 * every due date a month stale until the next first. Daily and idempotent, the
 * next run repairs whatever the last one missed, and a run with nothing to do
 * writes nothing.
 *
 * A billing day that is missing or unreadable is counted and left alone — the
 * command still succeeds, because a legacy row is a fact to report, not a
 * failure of the run. A database failure is not caught: it fails the command
 * and the scheduler logs it.
 */
final class RefreshCurrentDueDatesCommand extends Command
{
    protected $signature = 'accounts:refresh-current-due-dates
        {--dry-run : count what would change, write nothing}';

    protected $description = 'Move every account\'s payment_due_date to its billing day in the current month.';

    /**
     * The schedule entry, defined here so the provider and the test register
     * one and the same thing.
     *
     * The application timezone is named explicitly: "after midnight" means the
     * estate's midnight, and a scheduler left on UTC (or on a
     * `schedule_timezone` set for something else) would project into a month
     * three hours early or late.
     */
    public static function schedule(Schedule $schedule): Event
    {
        return $schedule->command('accounts:refresh-current-due-dates')
            ->dailyAt('00:10')
            ->timezone((string) config('app.timezone'))
            ->withoutOverlapping()
            ->onOneServer();
    }

    public function handle(CurrentMonthDueDateRefresher $refresher): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $result = $refresher->refresh(CarbonImmutable::instance(now()), $dryRun);

        $this->line(sprintf('payment_due_date: %s for %s', $dryRun ? 'dry run' : 'refreshed', $result->month));
        $this->line("  examined: {$result->examined}");
        $this->line("  valid billing day: {$result->valid}");
        $this->line(($dryRun ? '  would change: ' : '  changed: ').$result->changed);
        $this->line(($dryRun ? '  already current: ' : '  unchanged: ').$result->current);
        $this->line("  skipped, no billing day: {$result->missing}");
        $this->line("  skipped, unreadable billing day: {$result->invalid}");
        foreach ($result->invalidSample as $row) {
            $this->line("    #{$row['id']} account {$row['account_number']}: payment_date «{$row['payment_date']}»");
        }

        return self::SUCCESS;
    }
}
