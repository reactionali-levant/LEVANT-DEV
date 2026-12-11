<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Console\Commands;

use App\Modules\Accounts\Services\Plans\LegacyCommercialPlanBackfill;
use Illuminate\Console\Command;
use RuntimeException;

final class BackfillLegacyCommercialPlansCommand extends Command
{
    protected $signature = 'accounts:backfill-legacy-plans
        {--price-100gb= : Existing USD 65 monthly legacy-100gb price version}
        {--price-unlimited= : Existing USD 130 monthly legacy-unlimited price version}
        {--apply : Apply the reviewed candidates; otherwise read-only}
        {--expected-digest= : Digest from the reviewed dry run, required with --apply}
        {--json : Machine-readable census and review digest}';

    protected $description = 'Link legacy account agreements to existing catalog plans. Dry-run by default.';

    public function handle(LegacyCommercialPlanBackfill $backfill): int
    {
        $prices = [];
        foreach (['100gb', 'unlimited'] as $package) {
            $value = $this->option('price-'.$package);
            if ($value === null) {
                continue;
            }
            $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($id === false) {
                $this->error('Invalid price id: '.$package);

                return self::FAILURE;
            }
            $prices[$package] = $id;
        }
        try {
            $result = $backfill->run($prices, (bool) $this->option('apply'), $this->option('expected-digest'));
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        if ($this->option('json')) {
            $this->line(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        }
        $this->info($result['mode'] === 'dry_run' ? 'Dry run: nothing was written.' : 'Linked '.$result['written'].' account(s).');
        foreach ($result['counts'] as $state => $count) {
            $this->line($state.': '.$count);
        }
        foreach ($result['targets'] as $target) {
            $this->line($target['plan_key'].': plan '.$target['plan_id'].', price '.$target['price_id']);
            if ($target['supplier_baseline_missing']) {
                $this->warn($target['plan_key'].': supplier baseline is missing. Set it before monthly invoicing.');
            }
        }
        $this->line('Review digest: '.$result['digest']);
        $this->line('Use --json to review every account. Apply requires both explicit price IDs and --expected-digest.');

        return self::SUCCESS;
    }
}
