<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Console\Commands;

use App\Modules\Accounts\Services\ProviderSync\ProviderFixedPlanBindingHolds;
use Illuminate\Console\Command;

final class FixedPlanBindingHoldsCommand extends Command
{
    protected $signature = 'accounts:fixed-plan-binding-holds
        {--json : Every held account, machine-readable}';

    protected $description = 'Read-only: accounts a plan-change execution holds out of the fixed-plan binding, and which of them only a finished execution holds.';

    public function handle(ProviderFixedPlanBindingHolds $holds): int
    {
        $result = $holds->build();
        if ($this->option('json')) {
            $this->line(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        }

        $this->info('Fixed-plan mode now: '.$result['mode'].'. Read-only — nothing was written, locked or audited.');
        foreach ($result['counts'] as $label => $count) {
            $this->line($label.': '.$count);
        }
        $states = static fn (array $row): string => implode(', ', array_map(static fn (array $e): string => $e['state'].($e['verified_at'] === null ? '' : ' @ '.$e['verified_at']), $row['executions']));
        $released = array_filter($result['rows'], static fn (array $row): bool => $row['hold'] === ProviderFixedPlanBindingHolds::RELEASED_BY_FIX);
        $this->line('');
        $this->line('Held today only by a finished execution (potentially affected):');
        $this->table(['account id', 'executions', 'evidence', 'last binding', 'plan differs', 'plan now → read'], array_map(
            static fn (array $row): array => [$row['account_id'], $states($row), $row['evidence'],
                $row['last_binding'] === null ? '-' : $row['last_binding']['state'].' / '.$row['last_binding']['reason'],
                $row['plan_difference'] === null ? '-' : ($row['plan_difference'] ? 'yes' : 'no'),
                ($row['current_plan_key'] ?? '-').' → '.($row['mapped_plan_key'] ?? '-')],
            array_values($released),
        ));
        $owned = array_filter($result['rows'], static fn (array $row): bool => $row['hold'] === ProviderFixedPlanBindingHolds::STILL_OWNED);
        $this->line('Still held after the fix (a pending request or an unfinished execution):');
        $this->table(['account id', 'held by', 'executions'], array_map(
            static fn (array $row): array => [$row['account_id'], implode(', ', $row['held_now_by']), $states($row)],
            array_values($owned),
        ));

        return self::SUCCESS;
    }
}
