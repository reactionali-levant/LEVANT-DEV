<?php

declare(strict_types=1);

namespace App\Platform\Console;

use App\Modules\StarlinkIntake\Services\EntityBound\EntityBoundReadinessService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Read-only preflight: is this runtime actually able to serve production?
 *
 * Answers a different question from the estate verifiers. Those ask whether the
 * *data* is ready; this asks whether the *machine* is — that the database and
 * cache answer, that private storage is writable, that migrations are applied,
 * that a queue worker exists if anything depends on one.
 *
 * ## Two verdicts, deliberately separate
 *
 * `deployment` — may this build serve traffic at all.
 * `feature` — is the estate ready for entity-bound intake to be switched on.
 *
 * Collapsing them would make a disabled rollout flag look like a broken
 * deployment, and the exit code would stop meaning anything. **A disabled flag is
 * not an error**; it is the correct state until the estate is ready.
 *
 * ## Never prints a secret
 *
 * Every check reports presence and shape, never a value. An app key, a bot token
 * and a webhook secret are all reported as configured or missing, because a
 * preflight is something people run in a shared terminal and paste into a ticket.
 */
final class VerifyRuntimeCommand extends Command
{
    protected $signature = 'production:verify-runtime {--json : Machine-readable output.}';

    protected $description = 'Read-only check that this runtime can serve production. Never prints secret values.';

    /** @var list<array{area:string,check:string,ok:bool,detail:string,blocking:bool}> */
    private array $results = [];

    public function handle(EntityBoundReadinessService $readiness): int
    {
        // Artisan resolves this command once and reuses the instance, so without
        // this reset a second invocation in the same process appends to the first
        // run's results: every check duplicated, and — worse — a failure from the
        // earlier run still counted in `deploymentBlocked`, so the verdict could
        // never recover no matter what was fixed in between. A one-shot CLI run
        // never sees it, which is why it survived.
        $this->results = [];

        $this->environment();
        $this->database();
        $this->cacheAndQueue();
        $this->storage();
        $this->artifacts();
        $this->scheduler();
        $this->schema();
        $this->telegram();
        $this->limits();
        $this->featureReadiness($readiness);

        $deploymentBlocked = array_filter(
            $this->results,
            static fn (array $r): bool => ! $r['ok'] && $r['blocking'] && $r['area'] !== 'feature',
        );
        $featureBlocked = array_filter(
            $this->results,
            static fn (array $r): bool => ! $r['ok'] && $r['area'] === 'feature',
        );

        if ($this->option('json')) {
            $this->line((string) json_encode([
                'deployment_ready' => $deploymentBlocked === [],
                'feature_ready' => $featureBlocked === [],
                'checks' => $this->results,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

            return $deploymentBlocked === [] ? self::SUCCESS : self::FAILURE;
        }

        $area = null;
        foreach ($this->results as $result) {
            if ($result['area'] !== $area) {
                $area = $result['area'];
                $this->newLine();
                $this->line(strtoupper($area));
            }
            $mark = $result['ok'] ? '  ok  ' : ($result['blocking'] ? ' FAIL ' : ' warn ');
            $this->line(sprintf('%s %-38s %s', $mark, $result['check'], $result['detail']));
        }

        $this->newLine();
        $this->line('deployment ready : '.($deploymentBlocked === [] ? 'yes' : 'NO'));
        // Reported, never blocking. The flag is meant to be off until the estate
        // is ready, so a "no" here is a plan, not a fault.
        $this->line('feature ready    : '.($featureBlocked === [] ? 'yes' : 'no (entity-bound intake must stay disabled)'));

        return $deploymentBlocked === [] ? self::SUCCESS : self::FAILURE;
    }

    private function record(string $area, string $check, bool $ok, string $detail, bool $blocking = true): void
    {
        $this->results[] = compact('area', 'check', 'ok', 'detail', 'blocking');
    }

    private function environment(): void
    {
        $env = (string) config('app.env');
        $this->record('environment', 'APP_ENV', $env !== '', $env === '' ? 'not set' : $env);
        $this->record(
            'environment', 'APP_DEBUG disabled in production',
            ! (config('app.debug') && $env === 'production'),
            config('app.debug') ? 'debug is ON' : 'off',
        );
        // Presence only. Printing a key into a shared terminal is exactly the sort
        // of leak a preflight should not cause.
        $this->record('environment', 'APP_KEY present', config('app.key') !== null && config('app.key') !== '', 'configured');
        $this->record('environment', 'APP_URL set', (string) config('app.url') !== '', (string) config('app.url'));
    }

    private function database(): void
    {
        try {
            DB::connection()->getPdo();
            $this->record('database', 'connection', true, (string) config('database.default'));
        } catch (Throwable $e) {
            $this->record('database', 'connection', false, 'unreachable');

            return;
        }

        try {
            $migrator = app('migrator');
            // Every path the app actually migrates from, modules included — the
            // default path alone under-counts and would report a half-migrated
            // deploy as complete.
            $paths = array_values(array_unique(array_merge($migrator->paths(), [database_path('migrations')])));
            $files = $migrator->getMigrationFiles($paths);
            $ran = array_flip($migrator->getRepository()->getRan());

            $pending = array_filter(
                array_keys($files),
                static fn (string $name): bool => ! isset($ran[$name]),
            );

            // Pending migrations are blocking. Serving traffic against a schema
            // the code does not expect is how a deploy turns into a data problem.
            $this->record(
                'database', 'migrations up to date',
                $pending === [],
                $pending === []
                    ? count($files).' applied'
                    : count($pending).' pending of '.count($files),
            );
        } catch (Throwable) {
            $this->record('database', 'migrations up to date', false, 'could not read migration state', false);
        }
    }

    private function cacheAndQueue(): void
    {
        try {
            $probe = 'runtime-probe-'.bin2hex(random_bytes(4));
            Cache::put($probe, 1, 5);
            $ok = Cache::get($probe) === 1;
            Cache::forget($probe);
            $this->record('cache & queue', 'cache read/write', $ok, (string) config('cache.default'));
        } catch (Throwable) {
            $this->record('cache & queue', 'cache read/write', false, 'unavailable');
        }

        $driver = (string) config('queue.default');

        // `sync` is not a queue. Anything dispatched runs inside the request that
        // dispatched it, so a job written to be asynchronous silently is not —
        // which matters most for the slowest work, exactly where a queue was the
        // point. Reported as a warning rather than a failure because the platform
        // currently functions this way by configuration, not by accident.
        $this->record(
            'cache & queue', 'queue driver', $driver !== 'sync',
            $driver === 'sync' ? 'sync — jobs run inside the request, no worker involved' : $driver,
            false,
        );

        try {
            $this->record(
                'cache & queue', 'failed job storage',
                Schema::hasTable((string) config('queue.failed.table', 'failed_jobs')),
                (string) config('queue.failed.driver'),
                false,
            );
        } catch (Throwable) {
            $this->record('cache & queue', 'failed job storage', false, 'unreadable', false);
        }
    }

    private function storage(): void
    {
        foreach (['account_imports' => true, 'local' => false] as $disk => $blocking) {
            try {
                $probe = 'runtime-probe/'.bin2hex(random_bytes(4)).'.txt';
                Storage::disk($disk)->put($probe, 'ok');
                $ok = Storage::disk($disk)->get($probe) === 'ok';
                Storage::disk($disk)->delete($probe);
                $this->record('storage', "disk '{$disk}' readable/writable", $ok, 'ok', $blocking);
            } catch (Throwable) {
                $this->record('storage', "disk '{$disk}' readable/writable", false, 'not writable', $blocking);
            }
        }

        try {
            $disk = Storage::disk('account_imports');
            $files = $disk->exists('previews') ? $disk->allFiles('previews') : [];
            $bytes = 0;
            foreach ($files as $file) {
                $bytes += $disk->size($file);
            }
            $this->record(
                'storage', 'preview artifact directory', true,
                count($files).' file(s), '.number_format($bytes).' bytes', false,
            );
        } catch (Throwable) {
            $this->record('storage', 'preview artifact directory', false, 'unreadable', false);
        }
    }

    /**
     * Can the web server read what this release generated?
     *
     * A deploy shell left on `umask 077` after a private backup made the
     * config/route/view caches and the SPA build owner-only (2026-11): this
     * command, run as the deploy user, read them fine and passed, while
     * PHP-FPM and nginx, as `www-data`, could not. So the mode bits are
     * reported, and the umask of the shell running this — the same shell
     * that ran the release, if it follows OPERATIONS.md § 2.
     *
     * Warnings, never blocking: this process cannot know which user the web
     * server runs as, and an owner-only file owned by that user is fine. The
     * detail names the paths, relative to the application, never a content.
     */
    private function artifacts(): void
    {
        $umask = umask();
        $hides = DeployArtifactReadability::umaskHidesFromOthers($umask);
        $this->record(
            'deploy artifacts', 'shell umask', ! $hides,
            sprintf('%04o', $umask).($hides ? ' — files this shell creates are owner-only; reset it (umask 022) before caching or building' : ''),
            false,
        );

        $ownerOnly = DeployArtifactReadability::ownerOnly([
            base_path('bootstrap/cache'),
            public_path('build'),
            public_path('build/assets'),
            storage_path('framework/views'),
        ]);
        $relative = array_map(
            static fn (string $path): string => ltrim(str_replace(base_path(), '', $path), DIRECTORY_SEPARATOR),
            array_slice($ownerOnly, 0, 5),
        );
        $this->record(
            'deploy artifacts', 'generated files readable beyond their owner', $ownerOnly === [],
            $ownerOnly === []
                ? 'yes'
                : count($ownerOnly).' owner-only (e.g. '.implode(', ', $relative).') — unreadable to a web server running as another user',
            false,
        );
    }

    /**
     * Is the scheduler actually running?
     *
     * Seven jobs are registered and, on the production server, none of them has
     * ever run — cron was never pointed at `schedule:run`. That produced no
     * error and no log line: a job that never fires is silent, and the prunes it
     * was meant to perform are simply undone. It was found by looking, not by
     * being told.
     *
     * The heartbeat in routes/console.php is written every five minutes; this
     * reads it.
     *
     * The array cache case is reported as unknown rather than as a failure, and
     * that distinction is the whole point of this method existing. An in-memory
     * store cannot carry a value between the scheduler's process and this one,
     * so "no heartbeat" there means "I cannot tell" — and a check that answers
     * "broken" when it means "I could not look" is how people learn to ignore
     * checks.
     */
    private function scheduler(): void
    {
        $store = config('cache.default');
        if ($store === 'array' || $store === 'null') {
            $this->record(
                'scheduler', 'heartbeat', false,
                "cache store '{$store}' cannot persist between processes — not measurable here",
                blocking: false,
            );

            return;
        }

        $beat = Cache::get('platform.scheduler.heartbeat');
        if (! is_string($beat)) {
            $this->record(
                'scheduler', 'heartbeat', false,
                'never seen — cron is probably not running `php artisan schedule:run`',
            );

            return;
        }

        try {
            // Rounded: Carbon returns a float here, and a heartbeat reported as
            // `0.048306666666667 minute(s) ago` is precision nobody asked for in a
            // line meant to be read at a glance.
            $age = (int) round(CarbonImmutable::parse($beat)->diffInMinutes(CarbonImmutable::now()));
        } catch (Throwable) {
            $this->record('scheduler', 'heartbeat', false, 'unreadable timestamp');

            return;
        }

        // Written every five minutes; fifteen allows for a slow tick and a
        // restart without crying wolf.
        $this->record(
            'scheduler', 'heartbeat', $age <= 15,
            $age <= 15 ? "last beat {$age} minute(s) ago" : "stale — last beat {$age} minute(s) ago",
        );
    }

    private function schema(): void
    {
        // The tables and indexes the platform cannot serve without. Named
        // explicitly so a half-migrated deploy is caught here rather than by a
        // user hitting a 500.
        foreach ([
            'users', 'starlink_accounts', 'classifications', 'entities', 'distribution_places',
            'account_import_batches', 'account_import_journal', 'audit_events',
            'platform_permissions', 'platform_user_permissions',
        ] as $table) {
            $this->record('schema', "table {$table}", Schema::hasTable($table), Schema::hasTable($table) ? 'present' : 'MISSING');
        }

        $this->record(
            'schema', 'distribution_places.public_code',
            Schema::hasColumn('distribution_places', 'public_code'),
            Schema::hasColumn('distribution_places', 'public_code') ? 'present' : 'MISSING — Phase 5 migration not applied',
        );

        foreach (['entities' => 'entities_name_normalized_index', 'distribution_places' => 'places_name_normalized_index'] as $table => $index) {
            $present = $this->indexExists($table, $index);
            // Not blocking: without it imports still work, they just scan. The
            // audit records the measured cost.
            $this->record('schema', "index {$index}", $present, $present ? 'present' : 'missing — hierarchy priming will scan', false);
        }
    }

    private function indexExists(string $table, string $index): bool
    {
        try {
            if (DB::getDriverName() !== 'mysql') {
                return true;
            }

            return DB::select(
                'SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ? LIMIT 1',
                [$table, $index],
            ) !== [];
        } catch (Throwable) {
            return false;
        }
    }

    private function telegram(): void
    {
        // Presence and shape only. A bot token in a preflight transcript is a
        // leaked bot token.
        // `telegram.webhook_secret` was the original key here and it resolves to
        // null on every install: there is no config/telegram.php and no root
        // `telegram` namespace in this project — only `platform.telegram` and
        // `starlink_helper.telegram`. The intake secret lives beside the intake
        // bot token, in `starlink_intake`.
        //
        // The effect was a warning that could never clear, in every deploy
        // transcript, whatever the operator actually configured. Less dangerous
        // than a green that can never fail, but the same defect: a check reading
        // a name that does not exist, reporting on nothing.
        foreach ([
            'intake bot token' => 'starlink_intake.bot_token',
            'intake webhook secret' => 'starlink_intake.webhook_secret',
        ] as $label => $key) {
            $value = config($key);
            $set = is_string($value) && $value !== '';
            $this->record('telegram', $label, $set, $set ? 'configured' : 'not configured', false);
        }
    }

    /**
     * The operational ceilings this build actually enforces.
     *
     * Reported rather than judged. These are product decisions, and a preflight
     * that called one of them "wrong" would be asserting an opinion. What it can
     * usefully do is state them, so somebody reading a deploy transcript does not
     * have to go and read the config to know what the box will accept.
     *
     * The one it does judge is asynchronous import, because "expected false" is a
     * fact about this build rather than a preference: there is no queue worker,
     * and a build claiming otherwise would be misconfigured.
     */
    private function limits(): void
    {
        $csv = (int) config('accounts.export.csv_max_rows');
        $xlsx = (int) config('accounts.export.xlsx_max_rows');
        // `max_rows` and not a second key: this is the ceiling the reader
        // actually enforces, so the invariant below compares two real numbers.
        $preview = (int) config('accounts.smart_import.max_rows');
        $apply = (int) config('accounts.smart_import.apply_max_rows');

        $this->record('limits', 'smart import preview rows', true, (string) $preview, false);
        $this->record('limits', 'smart import apply rows', true, (string) $apply, false);
        $this->record('limits', 'CSV export rows', true, (string) $csv, false);
        $this->record('limits', 'XLSX export rows', true, (string) $xlsx, false);

        // A larger apply than preview would mean a batch could be accepted for
        // writing that was never fully inspected.
        $this->record(
            'limits', 'apply limit within preview limit',
            $apply <= $preview,
            $apply <= $preview ? 'yes' : 'apply exceeds preview — a batch could be applied unseen',
        );

        // CSV is the format for a large export. If that stops being true the UI
        // guidance becomes wrong.
        $this->record(
            'limits', 'CSV supports more rows than XLSX',
            $csv > $xlsx,
            $csv > $xlsx ? 'yes' : 'XLSX now allows more than CSV — the UI advice is inverted',
            false,
        );

        $this->queueWorker();
    }

    /**
     * Is a queue worker actually consuming?
     *
     * The previous version of this could not be satisfied. It reported `ok`
     * only when the driver was `sync`, and warned otherwise with the words "no
     * worker is verified" — while never looking for one. A correctly configured
     * server running a worker under supervisor produced a warning it had no way
     * to clear, which is how a report teaches people to skim it.
     *
     * The honest question is not "is a queue configured" but "is anything
     * draining it", and that has three answers rather than two:
     *
     *   - the driver is `sync`      → nothing to drain; the apply is inline
     *   - work is waiting and old   → nobody is consuming, and that is a fault
     *   - the queue is empty        → NOT MEASURABLE. An idle queue and a dead
     *                                 worker look identical from here, and
     *                                 saying "ok" would be a guess
     *
     * The third is the one worth being careful about. Same rule as the
     * scheduler heartbeat and the estate health counters: "I could not tell"
     * must not be reported as "fine".
     */
    private function queueWorker(): void
    {
        if ((string) config('queue.default') === 'sync') {
            $this->record('queue', 'worker', true, 'not needed — the driver is sync and apply runs inline', false);

            return;
        }

        try {
            $oldest = DB::table('jobs')->min('available_at');
            $pending = (int) DB::table('jobs')->count();
        } catch (Throwable) {
            $this->record('queue', 'worker', false, 'the jobs table is unreadable', false);

            return;
        }

        if ($pending === 0) {
            $this->record(
                'queue', 'worker', false,
                'queue empty — an idle worker and a dead one look the same from here, so this is not measurable',
                blocking: false,
            );

            return;
        }

        // Work that has been waiting minutes is work nobody is taking.
        $waitingSeconds = time() - (int) $oldest;
        $stalled = $waitingSeconds > 300;

        $this->record(
            'queue', 'worker', ! $stalled,
            $stalled
                ? "{$pending} job(s) waiting, oldest for ".(int) round($waitingSeconds / 60).' minute(s) — nothing is consuming the queue'
                : "{$pending} job(s) in flight, oldest queued {$waitingSeconds}s ago",
            blocking: false,
        );
    }

    /**
     * Entity-bound readiness, asked of the service that owns the question.
     *
     * ## Why this stopped deciding for itself
     *
     * It used to derive `feature_ready` from one condition: no active place
     * without a public code. On an estate with no places at all, `COUNT(*)` is
     * 0, the condition holds, and the command reported `feature ready : yes`
     * while `intake:verify-entity-bound-readiness` reported `Not ready` and
     * exited 1 on the same database — 66 active senders, none linked to a
     * platform user, none carrying an entity. Two commands, one estate,
     * opposite answers, and the reassuring one was the one that had checked
     * least.
     *
     * A check passing because its subject does not exist is the same failure as
     * a counter reading a table that does not exist: it cannot fail, so its
     * green means nothing, and it sits directly in front of the decision to
     * enable the flag.
     *
     * `EntityBoundReadinessService` already judges places *and* senders, and
     * `problemsFor()` is the same code the intake path uses to admit or refuse a
     * sender at request time. Deferring to it means this command cannot drift
     * from the gate it is reporting on — the previous version was a second,
     * weaker implementation of a third of the rule.
     *
     * Counts only, never the ids the service returns. This output is designed to
     * be pasted into tickets, and the dedicated verifier is where an operator
     * repairing an estate goes for the row-level list.
     */
    private function featureReadiness(EntityBoundReadinessService $readiness): void
    {
        $enabled = (bool) config('starlink_intake.entity_bound.enabled');
        // Stated, never judged. Off is the correct state until the estate is ready.
        $this->record('feature', 'entity-bound intake flag', true, $enabled ? 'ENABLED' : 'disabled (expected before rollout)', false);

        try {
            $report = $readiness->report();

            $places = $report['places'];
            $senders = $report['senders'];

            // An estate with nothing in it is not a ready estate, and saying so
            // is the whole point of this change. "0 checked" is reported rather
            // than smoothed into a pass.
            $this->record(
                'feature', 'active places carrying a public code',
                $places['failures'] === [] && $places['checked'] > 0,
                $places['checked'] === 0
                    ? 'no active places exist'
                    : ($places['failures'] === [] ? 'all '.$places['checked'] : count($places['failures']).' of '.$places['checked'].' unusable'),
            );

            $this->record(
                'feature', 'active senders ready to file',
                $senders['failures'] === [] && $senders['checked'] > 0,
                $senders['checked'] === 0
                    ? 'no active senders exist'
                    : ($senders['failures'] === []
                        ? 'all '.$senders['checked']
                        : count($senders['failures']).' problems across '.$senders['checked'].' senders'),
            );

            // No local judgement left. This once read
            // `$report['ready'] && checked > 0 && checked > 0`, which produced
            // `ok: false` beside `detail: "passes"` — the guard disagreeing with
            // the sentence next to it, because `ready` was still true on an empty
            // estate. The emptiness rule now lives in the service, where the
            // dedicated verifier reads it too, so both commands answer from one
            // place and this one only reports.
            $this->record(
                'feature', 'entity-bound readiness verifier',
                $report['ready'],
                $report['ready'] ? 'passes' : 'fails — run intake:verify-entity-bound-readiness for the detail',
            );
        } catch (Throwable) {
            // Unreadable is not ready. The old version's catch reported a single
            // failed check; this one must not leave the other two absent and
            // silently unblocking.
            foreach ([
                'active places carrying a public code',
                'active senders ready to file',
                'entity-bound readiness verifier',
            ] as $check) {
                $this->record('feature', $check, false, 'unreadable');
            }
        }
    }
}
