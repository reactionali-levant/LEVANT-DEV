<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Console\Commands;

use App\Models\User;
use App\Modules\Accounts\Services\Plans\FixedPlanReadMapProvisioning;
use Illuminate\Console\Command;
use RuntimeException;

final class ProvisionFixedPlanReadMapsCommand extends Command
{
    protected $signature = 'accounts:provision-fixed-plan-read-maps
        {--apply : Create the reviewed ready rows; otherwise read-only}
        {--expected-digest= : Digest from the reviewed dry run, required with --apply}
        {--reviewer= : Id of the user who reviewed the dry run (needs starlink-plans.manage), required with --apply. Recorded, not authenticated: the OS account that ran it is recorded beside}
        {--json : Every signature, its plan and price, and the review digest}';

    protected $description = 'Provision the reviewed provider read signatures that bind fixed plans. Dry-run by default; never a provider, account or price write.';

    public function handle(FixedPlanReadMapProvisioning $provisioning): int
    {
        $reviewer = null;
        $reviewerOption = $this->option('reviewer');
        if ($reviewerOption !== null) {
            $id = filter_var($reviewerOption, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $reviewer = $id === false ? null : User::query()->find($id);
            if ($reviewer === null) {
                $this->error('Unknown reviewer: '.$reviewerOption);

                return self::FAILURE;
            }
        }
        try {
            $result = $provisioning->run($reviewer, (bool) $this->option('apply'), $this->option('expected-digest'));
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        if ($this->option('json')) {
            $this->line(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        }

        $this->info($result['mode'] === 'dry_run' ? 'Dry run: nothing was written.' : 'Provisioned '.$result['written'].' signature(s).');
        foreach ($result['counts'] as $state => $count) {
            $this->line($state.': '.$count);
        }
        $this->table(
            ['state', 'base product', 'family', 'blocks', 'plan', 'price', 'sell', 'supplier', 'lines', 'evidence'],
            array_map(static fn (array $row): array => [
                $row['state'],
                $row['signature']['base_product_id'],
                $row['signature']['family'],
                implode(' + ', array_map(static fn (array $b): string => $b['units'].'×'.$b['product_id'], $row['signature']['recurring_blocks'])) ?: '-',
                $row['plan_key'].($row['plan_id'] === null ? '' : ' #'.$row['plan_id']),
                $row['price_id'] ?? '-',
                $row['sell_price_minor'] === null ? '-' : $row['currency'].' '.number_format($row['sell_price_minor'] / 100, 2),
                $row['supplier_baseline_missing'] === null ? '-'
                    : ($row['supplier_baseline_missing'] ? 'MISSING' : number_format($row['supplier_price_minor'] / 100, 2)),
                $row['lines_seen'],
                $row['evidence'],
            ], $result['rows']),
        );
        foreach ($result['rows'] as $row) {
            if ($row['price_effective_to'] !== null) {
                $this->warn($row['plan_key'].': price version #'.$row['price_id'].' closes '.$row['price_effective_to']
                    .' — its lines hold from then until this command re-points the row to the next version.');
            }
        }
        foreach ($result['unmapped'] as $product) {
            $this->warn('Not provisioned: '.$product['product_id'].' ('.$product['description'].', '.$product['lines_seen'].' line(s)): '.$product['reason']);
        }
        // Reachable by more than one combination of blocks, and none seen:
        // a person decides which binds; nothing here is provisioned.
        foreach ($result['unconfirmed'] as $plan) {
            $this->warn('For review, not provisioned: '.$plan['plan_key'].' ('.$plan['data_allowance_gb'].' GB, '.$plan['reason'].'): '
                .implode(' | ', $plan['configurations']));
        }
        $this->line('Review digest: '.$result['digest']);
        $this->line('Apply requires --apply --expected-digest=<digest> --reviewer=<user id>.');

        return self::SUCCESS;
    }
}
