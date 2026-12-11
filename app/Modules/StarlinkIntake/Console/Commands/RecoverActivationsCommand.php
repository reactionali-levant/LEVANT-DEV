<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Console\Commands;

use App\Modules\StarlinkIntake\Services\ActivationRecoveryService;
use App\Modules\StarlinkIntake\Services\ActivationWorkflowGate;
use Illuminate\Console\Command;
use Throwable;

final class RecoverActivationsCommand extends Command
{
    protected $signature = 'intake:activation-recover
                            {--dry-run : Inspect eligible records without mutation or Telegram sends}
                            {--limit=100 : Maximum records per recovery type}
                            {--job= : Restrict to one activation job ID}
                            {--type=all : waiting-for-account, failed-dispatch, stale-sending, failed-completion, expired-prompts, operator-notices, or all}
                            {--verbose-safe : Print safe aggregate counters}';

    protected $description = 'Run bounded, idempotent activation recovery.';

    public function handle(ActivationRecoveryService $recovery, ActivationWorkflowGate $gate): int
    {
        $dryRun = (bool) $this->option('dry-run');
        if (! $gate->enabled() && ! $dryRun) {
            $this->line('activation_recovery: disabled_noop');

            return self::SUCCESS;
        }
        $type = (string) $this->option('type');
        $allowed = ['waiting-for-account', 'failed-dispatch', 'stale-sending', 'failed-completion', 'expired-prompts', 'operator-notices', 'all'];
        if (! in_array($type, $allowed, true)) {
            $this->error('Invalid recovery type.');

            return self::FAILURE;
        }
        $limit = min(500, max(1, (int) $this->option('limit')));
        $jobOption = $this->option('job');
        if ($jobOption !== null && (! ctype_digit((string) $jobOption) || (int) $jobOption < 1)) {
            $this->error('Job must be a positive integer.');

            return self::FAILURE;
        }

        try {
            $summary = $recovery->recover($type, $limit, $jobOption === null ? null : (int) $jobOption, $dryRun);
        } catch (Throwable) {
            $this->error('activation_recovery: application_failure');

            return self::FAILURE;
        }

        $this->line('activation_recovery: '.($dryRun ? 'dry_run' : 'completed'));
        $this->line('examined: '.$summary['examined']);
        $this->line('changed: '.$summary['changed']);
        if ($this->option('verbose-safe')) {
            $this->line('external_attempted: '.$summary['external_attempted']);
        }

        return self::SUCCESS;
    }
}
