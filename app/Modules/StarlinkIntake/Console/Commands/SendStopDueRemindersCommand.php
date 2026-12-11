<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Console\Commands;

use App\Modules\StarlinkIntake\Services\StopDueReminder\StopDueReminderService;
use Illuminate\Console\Command;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Throwable;

/**
 * Sends the near-due warnings open stop requests owe (`StopDueReminderService`):
 * a first warning the approval's own send did not deliver, every six-hourly
 * repeat, and a retry after a failed or unreachable one — and ends the
 * reminders whose request has closed.
 *
 * It only DELIVERS. It never arms a reminder, never moves a due date, never
 * touches a request or an account. The six hours live in each reminder's
 * `next_reminder_at`; this runs hourly so a reminder owed a minute after one
 * run waits an hour, not six, and a recipient who comes back is reached
 * within the hour.
 */
final class SendStopDueRemindersCommand extends Command
{
    protected $signature = 'intake:stop-due-reminders
                            {--dry-run : Report what is owed without sending or writing anything}
                            {--limit=100 : Maximum reminders per run}';

    protected $description = 'Send owed near-due warnings for open stop requests (bounded, idempotent).';

    /**
     * The schedule entry, defined here so the provider and the test register
     * one and the same thing.
     *
     * Hourly, in the application timezone like the due-date rollover it reads
     * after. The overlap lock expires inside the hour, so a run that crashed
     * does not hold the next one off for a day; the reminders' own claims are
     * what make an overlap harmless.
     */
    public static function schedule(Schedule $schedule): Event
    {
        return $schedule->command('intake:stop-due-reminders --limit=100')
            ->hourly()
            ->timezone((string) config('app.timezone'))
            ->withoutOverlapping(50)
            ->onOneServer();
    }

    public function handle(StopDueReminderService $reminders): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $limit = min(500, max(1, (int) $this->option('limit')));

        try {
            $summary = $reminders->sweep($limit, $dryRun);
        } catch (Throwable $e) {
            report($e);
            $this->error('stop_due_reminders: application_failure');

            return self::FAILURE;
        }

        $this->line('stop_due_reminders: '.($dryRun ? 'dry_run' : 'completed'));
        foreach ($summary as $key => $count) {
            $this->line("{$key}: {$count}");
        }

        return $summary['errors'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
