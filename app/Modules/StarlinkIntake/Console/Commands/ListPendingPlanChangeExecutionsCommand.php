<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Console\Commands;

use App\Modules\Accounts\Services\Plans\DynamicPlans;
use App\Modules\StarlinkIntake\Models\IntakePlanChangeExecution as Execution;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Read-only roster of «تغيير الباقة» executions that still hold a request — the
 * ones in flight when the automated-write kill-switch
 * (`PLANS_AUTOMATED_PLAN_CHANGE_ENABLED`) is turned off, so the owner can verify
 * what was already granted before deciding anything else.
 *
 * SELECTs only: it never claims, writes, reports, retries or audits. Turning the
 * switch off already stops every NEW and PENDING claim from becoming a fresh
 * write (the claim is refused); a grant listed here that is still `claimed`
 * within its lease may have a write in flight whose real outcome will still be
 * recorded through the normal result/sync path — that is the point, not a leak.
 */
final class ListPendingPlanChangeExecutionsCommand extends Command
{
    protected $signature = 'intake:plan-change-pending {--json : machine-readable output}';

    protected $description = 'Read-only: list plan-change executions that still hold a request (claimed/unresolved/scheduled).';

    /** A request is still spoken for only while an execution holds its slot. */
    private const PENDING_STATES = [
        Execution::STATE_CLAIMED,
        Execution::STATE_VERIFICATION_UNKNOWN,
        Execution::STATE_SCHEDULED,
    ];

    public function handle(): int
    {
        $now = Carbon::now();
        $pending = Execution::query()
            ->where('active_slot', 1)
            ->whereIn('state', self::PENDING_STATES)
            ->orderBy('claimed_at')
            ->get()
            ->map(fn (Execution $execution): array => [
                'public_id' => $execution->public_id,
                'state' => $execution->state,
                'hold' => $execution->hold($now),
                'account_number' => $execution->account_number,
                'submission_reference' => $execution->submission_reference,
                'execution_kind' => $execution->execution_kind,
                'executed_by_user_id' => $execution->executed_by_user_id,
                'claimed_at' => $execution->claimed_at?->toIso8601String(),
                'lease_expires_at' => $execution->lease_expires_at?->toIso8601String(),
                // A claimed grant past its lease is no longer a write in flight;
                // it holds the request as 'unresolved' until a result or a sync.
                'lease_expired' => $execution->state === Execution::STATE_CLAIMED
                    && $execution->lease_expires_at !== null
                    && $now->greaterThanOrEqualTo($execution->lease_expires_at),
            ])
            ->values()
            ->all();

        $report = [
            'read_only' => true,
            'automated_plan_change_enabled' => DynamicPlans::automatedPlanChangeEnabled(),
            'pending_count' => count($pending),
            'by_state' => array_count_values(array_column($pending, 'state')),
            'executions' => $pending,
        ];

        if ($this->option('json')) {
            $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        }

        $this->line('automated_plan_change_enabled: '.($report['automated_plan_change_enabled'] ? 'true' : 'false'));
        $this->line('pending (holding a request): '.$report['pending_count']);
        foreach ($report['by_state'] as $state => $count) {
            $this->line('  '.$state.': '.$count);
        }
        foreach ($pending as $row) {
            $this->line(sprintf(
                '%s  acct=%s  ref=%s  state=%s  hold=%s%s  by=%s',
                $row['public_id'],
                $row['account_number'],
                $row['submission_reference'],
                $row['state'],
                (string) $row['hold'],
                $row['lease_expired'] ? '  (lease expired)' : '',
                (string) $row['executed_by_user_id'],
            ));
        }

        return self::SUCCESS;
    }
}
