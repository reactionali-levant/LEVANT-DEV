<?php

declare(strict_types=1);

use App\Modules\Accounts\Models\AccountBulkApplication;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', fn () => $this->comment('Stay focused. Ship secure code.'))
    ->purpose('Display a short reminder.');

/*
|--------------------------------------------------------------------------
| Scheduled jobs
|--------------------------------------------------------------------------
|
| Run on the server with `php artisan schedule:run` invoked every minute by
| cron, or `php artisan schedule:work` on a long-running supervisor.
|
*/

/*
 * A heartbeat, so "the scheduler is not installed" is a thing the platform can
 * say rather than a thing somebody has to notice.
 *
 * The scheduled jobs below have never run on the production server, because cron
 * was never pointed at `schedule:run`. Nothing reported that — a job that never
 * fires produces no error, writes no log line, and leaves the prunes it was
 * meant to perform simply undone. It surfaced only when somebody went looking.
 *
 * This writes a timestamp every five minutes; `production:verify-runtime` reads
 * it and says how old it is. A stale or missing beat is the answer to "is the
 * scheduler running", asked directly instead of inferred from the absence of
 * symptoms.
 */
Schedule::call(function (): void {
    Cache::put('platform.scheduler.heartbeat', now()->toIso8601String(), now()->addDay());
})->everyFiveMinutes()->name('scheduler-heartbeat')->withoutOverlapping();

Schedule::command('platform:prune-pairing-codes')
    ->hourly()
    ->withoutOverlapping()
    ->onOneServer();

Schedule::command('excel-lab:prune')
    ->hourly()
    ->withoutOverlapping()
    ->onOneServer();

/*
 * A bulk notes append or plan is recorded by its preview's operation id so a
 * retry is never applied twice (AccountBulkSeal). The token lives a day; a
 * record older than two days can no longer match one, so it goes.
 */
Schedule::command('model:prune', ['--model' => [AccountBulkApplication::class]])
    ->daily()
    ->withoutOverlapping()
    ->onOneServer();
