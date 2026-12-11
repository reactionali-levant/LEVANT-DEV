<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Console\Commands;

use App\Modules\Accounts\Services\ProviderSync\ProviderFixedPlanBindingReport;
use Illuminate\Console\Command;

final class FixedPlanBindingReportCommand extends Command
{
    protected $signature = 'accounts:fixed-plan-binding-report
        {--json : Every account row, machine-readable}
        {--accounts=10 : Account numbers listed per transition in the table view}';

    protected $description = 'Read-only: what PROVIDER_FIXED_PLAN_SYNC_MODE=live would re-bind, from the recorded provider readings and the reviewed read signatures.';

    public function handle(ProviderFixedPlanBindingReport $report): int
    {
        $result = $report->build();
        if ($this->option('json')) {
            $this->line(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        }

        $this->info('Fixed-plan mode now: '.$result['mode'].'. Read-only — nothing was written.');
        foreach ($result['counts'] as $verdict => $count) {
            $this->line($verdict.': '.$count);
        }
        $this->line('linked accounts with no recorded reading: '.$result['linked_without_reading']);

        $limit = max(0, (int) $this->option('accounts'));
        $money = static fn (?int $minor): string => $minor === null ? '-' : number_format($minor / 100, 2);
        $this->table(['from plan', 'sells', 'to plan', 'sells', 'accounts', 'examples'], array_map(
            static fn (array $t): array => [
                $t['from_plan_key'] ?? '(unlinked)', $money($t['from_sell_minor']),
                $t['to_plan_key'], $money($t['to_sell_minor']), $t['count'],
                implode(', ', array_slice($t['accounts'], 0, $limit)),
            ],
            $result['transitions'],
        ));
        foreach ($result['unmatched_signatures'] as $unmatched) {
            $blocks = array_map(static fn (array $b): string => $b['units'].'×'.$b['product_id'].' ('.$b['unit_bytes'].' B)', $unmatched['signature']['recurring_blocks']);
            $this->warn(sprintf('No reviewed row: %s / %s%s — %d line(s), e.g. %s',
                $unmatched['signature']['base_product_id'], $unmatched['signature']['family'],
                $blocks === [] ? '' : ' / '.implode(' + ', $blocks), $unmatched['count'], $unmatched['example_account']));
        }
        $this->line('A sync still decides each line: see last_binding per account with --json.');

        return self::SUCCESS;
    }
}
