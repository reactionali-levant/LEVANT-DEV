<?php

declare(strict_types=1);

namespace Tests\Feature\Platform;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Every scheduled job names a command that exists.
 *
 * Written because one did not. `accounts:cleanup-inventory-imports` was
 * scheduled hourly, its command class was deleted with the inventory importer,
 * and the schedule entry stayed behind — so the hourly run would have failed
 * from the moment anybody installed the scheduler.
 *
 * Nothing noticed, and the reason is worth stating: the scheduler is not
 * installed on the production server, so *none* of these have ever run. One gap
 * was hiding another, and the hidden one would only have surfaced as an hourly
 * error in a log nobody was reading yet, immediately after fixing the visible
 * one.
 *
 * That is the shape this test guards against — not a typo, but a schedule
 * entry outliving the thing it schedules.
 */
final class ScheduledCommandsExistTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_scheduled_job_names_a_command_that_exists(): void
    {
        $registered = array_keys($this->app->make(Kernel::class)->all());
        $missing = [];

        foreach ($this->scheduledCommands() as $command) {
            if (! in_array($command, $registered, true)) {
                $missing[] = $command;
            }
        }

        $this->assertSame([], $missing,
            'scheduled but not defined — these would fail on every run: '.implode(', ', $missing));
    }

    public function test_the_schedule_is_not_empty(): void
    {
        // Guards the guard. Every assertion above passes against an empty
        // schedule, and an empty schedule is a plausible way to break this —
        // a provider that stops registering would look exactly like success.
        $this->assertNotEmpty(
            $this->scheduledCommands(),
            'nothing is scheduled, so the check above proved nothing',
        );
    }

    /**
     * The artisan command each scheduled event runs.
     *
     * Read off the real schedule rather than from a list in this file. A
     * transcribed copy would be a second thing to keep in step, and the drift
     * between two copies is the defect being prevented.
     *
     * @return list<string>
     */
    private function scheduledCommands(): array
    {
        $commands = [];

        foreach ($this->app->make(Schedule::class)->events() as $event) {
            // The command line looks like `"php" "artisan" name --flag`. Only
            // the name matters here; flags are the command's own business.
            if (preg_match('/artisan[\'"]?\s+[\'"]?([a-z0-9:_-]+)/i', (string) $event->command, $matches) === 1) {
                $commands[] = $matches[1];
            }
        }

        return array_values(array_unique($commands));
    }
}
