<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Console\Commands;

use App\Modules\Accounts\Services\ProviderServiceScheduleService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Cache;
use Throwable;

final class MarkProviderServiceSchedulesDueCommand extends Command
{
    public const EVIDENCE_KEY = 'platform.provider_service_schedules.last_run';

    public const SUCCESS_KEY = 'platform.provider_service_schedules.last_success';

    public const FAILURE_KEY = 'platform.provider_service_schedules.last_failure';

    public const LOCK_KEY = 'platform.provider_service_schedules.run';

    protected $signature = 'accounts:mark-provider-schedules-due
        {--limit=1000 : Maximum rows, clamped to 1..1000}
        {--dry-run : Inspect due rows without changing state or execution evidence}
        {--status : Read last task execution evidence only; never process accounts}';

    protected $description = 'Mark elapsed provider schedules as due, awaiting provider confirmation; never stop or bill a service.';

    public static function schedule(Schedule $schedule): Event
    {
        return $schedule->command('accounts:mark-provider-schedules-due')->everyMinute()->timezone('UTC')->withoutOverlapping(5)->onOneServer();
    }

    public function handle(ProviderServiceScheduleService $service): int
    {
        if ($this->option('status')) {
            $this->line(json_encode([
                'last_started' => $this->safeEvidence(Cache::get(self::EVIDENCE_KEY)),
                'last_success' => $this->safeEvidence(Cache::get(self::SUCCESS_KEY)),
                'last_failure' => $this->safeEvidence(Cache::get(self::FAILURE_KEY)),
                'now_utc' => CarbonImmutable::now('UTC')->toIso8601String(),
            ], JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        }

        $limit = max(1, min(1000, (int) $this->option('limit')));
        if ($this->option('dry-run')) {
            $count = $service->markDue($limit, true, 30);
            $this->line('Provider schedules due: '.$count.' (dry run, bounded batch)');

            return self::SUCCESS;
        }

        // Also exclude overlapping manual invocations, not only scheduler runs.
        try {
            $lock = Cache::lock(self::LOCK_KEY, 300);
            $acquired = $lock->get();
        } catch (Throwable) {
            $this->error('Provider schedule task unavailable: execution lock could not be acquired.');

            return self::FAILURE;
        }
        if (! $acquired) {
            $this->line('Provider schedule task already running; skipped.');

            return self::SUCCESS;
        }
        $started = CarbonImmutable::now('UTC')->format('Y-m-d\\TH:i:s.uP');
        try {
            $this->recordEvidence(self::EVIDENCE_KEY, ['status' => 'started', 'started_at' => $started]);
            $count = $service->markDue($limit, false, 30);
            $this->recordEvidence(self::SUCCESS_KEY, [
                'status' => 'completed', 'started_at' => $started,
                'completed_at' => CarbonImmutable::now('UTC')->toIso8601String(),
                'count' => $count, 'remaining_due_count' => $service->remainingDueCount(), 'limit' => $limit, 'time_budget_seconds' => 30,
                'scope' => 'bounded_batch_not_all_due_rows',
            ]);
            $this->line('Provider schedules due: '.$count.' (bounded batch)');

            return self::SUCCESS;
        } catch (Throwable) {
            // Never cache exception messages/SQL, identifiers or provider payloads.
            try {
                $this->recordEvidence(self::FAILURE_KEY, [
                    'status' => 'failed', 'started_at' => $started,
                    'failed_at' => CarbonImmutable::now('UTC')->toIso8601String(),
                    'error_code' => 'batch_failed', 'count' => null, 'remaining_due_count' => null,
                ]);
            } catch (Throwable) {
                // Cache failure can prevent evidence itself. Missing/stale evidence
                // must never be interpreted as successful execution.
            }
            $this->error('Provider schedule task failed; a batch may have been partially processed.');

            return self::FAILURE;
        } finally {
            try {
                $lock->release();
            } catch (Throwable) {
                // Lease expires after five minutes if cache is unavailable.
            }
        }
    }

    /** Do not let a slow older run replace a newer completion/failure. */
    private function recordEvidence(string $key, array $evidence): void
    {
        Cache::lock(self::LOCK_KEY.'.evidence', 10)->block(2, function () use ($key, $evidence): void {
            $previous = Cache::get($key);
            if (is_array($previous) && ($previous['started_at'] ?? '') > $evidence['started_at']) {
                return;
            }
            Cache::put($key, $evidence, now()->addDays(7));
        });
    }

    private function safeEvidence(mixed $evidence): ?array
    {
        if (! is_array($evidence)) {
            return null;
        }
        $safe = [];
        foreach (['status', 'started_at', 'completed_at', 'failed_at', 'count', 'remaining_due_count', 'limit', 'time_budget_seconds', 'scope', 'error_code'] as $key) {
            $value = $evidence[$key] ?? null;
            $allowed = $value === null || match ($key) {
                'status' => in_array($value, ['started', 'completed', 'failed'], true),
                'scope' => $value === 'bounded_batch_not_all_due_rows',
                'error_code' => $value === 'batch_failed',
                'started_at', 'completed_at', 'failed_at' => is_string($value) && preg_match('/^\\d{4}-\\d{2}-\\d{2}T\\d{2}:\\d{2}:\\d{2}(?:\\.\\d{1,6})?\\+00:00$/D', $value) === 1,
                'remaining_due_count' => is_int($value) && $value >= 0,
                'time_budget_seconds' => is_int($value) && $value >= 0 && $value <= 60,
                default => is_int($value) && $value >= 0 && $value <= 1000,
            };
            if ($allowed) {
                $safe[$key] = $value;
            }
        }

        return $safe;
    }
}
