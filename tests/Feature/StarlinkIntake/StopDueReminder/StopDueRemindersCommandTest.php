<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake\StopDueReminder;

use App\Modules\StarlinkIntake\Console\Commands\SendStopDueRemindersCommand;
use App\Modules\StarlinkIntake\Models\IntakeStopDueReminder;
use App\Modules\StarlinkIntake\Models\IntakeStopDueReminderDelivery;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\Support\Intake\StopDueReminderFixture;
use Tests\TestCase;

/**
 * `intake:stop-due-reminders`: what it reports, what a dry run leaves alone,
 * how it fails, and when the scheduler runs it.
 */
final class StopDueRemindersCommandTest extends TestCase
{
    use RefreshDatabase;
    use StopDueReminderFixture;

    private const COMMAND = 'intake:stop-due-reminders';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpStopDueFixture();
    }

    public function test_a_run_reports_what_it_sent_and_ended(): void
    {
        // One device, one open request at a time: the closed one first.
        $closed = $this->fileStop();
        $this->reject($closed);
        $open = $this->fileStop('menu:tempstop');
        $this->approve($open);
        $this->travelTo($this->at('2026-10-18 16:00'));

        $this->artisan(self::COMMAND)
            ->expectsOutputToContain('stop_due_reminders: completed')
            ->expectsOutputToContain('examined: 2')
            ->expectsOutputToContain('sent: 1')
            ->expectsOutputToContain('ended: 1')
            ->expectsOutputToContain('errors: 0')
            ->assertSuccessful();
    }

    public function test_a_dry_run_reports_and_sends_writes_nothing(): void
    {
        $submission = $this->fileStop();
        $this->approve($submission);
        $this->travelTo($this->at('2026-10-18 16:00'));
        $reminder = $this->reminderFor($submission);
        $before = $reminder->fresh()->toArray();
        $this->telegram->reset();

        $this->artisan(self::COMMAND, ['--dry-run' => true])
            ->expectsOutputToContain('stop_due_reminders: dry_run')
            ->expectsOutputToContain('sent: 1')
            ->assertSuccessful();

        $this->assertSame([], $this->telegram->renderHistory());
        $this->assertSame($before, $reminder->fresh()->toArray());
        $this->assertSame(1, IntakeStopDueReminderDelivery::query()->count());
    }

    /** A database failure is not a quiet skip: the run fails, and the claim rolls back with it. */
    public function test_a_failing_reminder_fails_the_run_and_is_left_unclaimed(): void
    {
        $submission = $this->fileStop();
        $this->approve($submission);
        $this->travelTo($this->at('2026-10-18 16:00'));
        Schema::rename('intake_stop_due_reminder_deliveries', 'intake_stop_due_reminder_deliveries_moved');

        $this->artisan(self::COMMAND)
            ->expectsOutputToContain('examined: 1')
            ->expectsOutputToContain('errors: 1')
            ->assertFailed();

        $this->assertSame(IntakeStopDueReminder::STATUS_ACTIVE, $this->reminderFor($submission)->status);
        $this->assertNull($this->reminderFor($submission)->claimed_at, 'a failed claim was left holding the reminder');
    }

    // ---- the schedule -----------------------------------------------------------------------

    /**
     * Hourly, in the APPLICATION timezone, without overlap, on one server —
     * asked of the entry the command defines, on a schedule built in another
     * zone, in a zone half an hour off UTC so the explicit zone is measured.
     */
    public function test_the_schedule_entry_is_hourly_on_the_application_clock(): void
    {
        config()->set('app.timezone', 'Asia/Kolkata');
        $event = SendStopDueRemindersCommand::schedule(new Schedule('America/New_York'));

        $this->assertSame('0 * * * *', $event->expression);
        $this->assertSame('Asia/Kolkata', $event->timezone);
        $this->assertTrue($event->withoutOverlapping);
        $this->assertSame(50, $event->expiresAt, 'the overlap lock must expire inside the hour');
        $this->assertTrue($event->onOneServer);

        $this->travelTo(CarbonImmutable::parse('2026-11-01 10:00:00', 'Asia/Kolkata'));
        $this->assertTrue($event->isDue($this->app));
        $this->travelTo(CarbonImmutable::parse('2026-11-01 10:00:00', 'UTC'));
        $this->assertFalse($event->isDue($this->app));
    }

    public function test_the_application_schedules_it_once(): void
    {
        $events = array_values(array_filter(
            $this->app->make(Schedule::class)->events(),
            fn (Event $event): bool => str_contains((string) $event->command, self::COMMAND),
        ));

        $this->assertCount(1, $events);
        $this->assertSame('0 * * * *', $events[0]->expression);
        $this->assertSame((string) config('app.timezone'), $events[0]->timezone);
        $this->assertTrue($events[0]->withoutOverlapping);
        $this->assertTrue($events[0]->onOneServer);
        $this->assertStringContainsString('--limit=100', (string) $events[0]->command);
        $this->assertStringNotContainsString('--dry-run', (string) $events[0]->command);
    }
}
