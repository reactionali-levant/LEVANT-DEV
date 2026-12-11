<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Console\Commands;

use App\Modules\Accounts\Services\DistributionPlacePublicCodeService;
use Illuminate\Console\Command;

/**
 * What the estate looks like before anybody writes to it.
 *
 * Read-only, and always exits zero: this reports, it does not judge. Whether
 * the estate is *ready* is `places:verify-public-codes`, which is the command a
 * deployment gate should call. Run this one first, read the counts, then decide
 * whether to run the backfill.
 *
 * Ids and codes only. A Distribution Place carries a name, an Entity and a
 * Classification, and an operator issuing identifiers needs none of them.
 */
final class ReportDistributionPlacePublicCodesCommand extends Command
{
    protected $signature = 'places:report-public-codes {--json : machine-readable output}';

    protected $description = 'Read-only report on Distribution Place public codes: how many exist, which are missing, which are wrong.';

    public function handle(DistributionPlacePublicCodeService $codes): int
    {
        $report = $codes->report();

        if (($report['migration_pending'] ?? false) && ! $this->option('json')) {
            $this->error('distribution_places.public_code does not exist yet — run `php artisan migrate --force` first.');

            return self::SUCCESS;
        }

        if ($this->option('json')) {
            $this->line((string) json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

            return self::SUCCESS;
        }

        $this->info(sprintf('Distribution Places: %d', $report['total']));
        $this->line(sprintf('  carrying a code:      %d', $report['with_code']));
        $this->line(sprintf('  valid codes:          %d', $report['valid']));
        $this->line(sprintf('  active, no code:      %d', count($report['active_missing'])));
        $this->line(sprintf('  inactive, no code:    %d', count($report['inactive_missing'])));
        $this->line(sprintf('  invalid codes:        %d', count($report['invalid'])));
        $this->line(sprintf('  duplicated codes:     %d', count($report['duplicates'])));

        if ($report['active_missing'] !== []) {
            $this->line('');
            $this->warn('Active places awaiting a code: '.implode(', ', $this->sample($report['active_missing'])));
        }
        foreach ($report['invalid'] as $row) {
            $this->error(sprintf('  place #%d has an invalid code [%s]', $row['id'], $row['reason']));
        }
        foreach ($report['duplicates'] as $row) {
            $this->error(sprintf('  code %s is held by places: %s', $row['code'], implode(', ', $row['ids'])));
        }

        $this->line('');
        if ($report['ready']) {
            $this->info('Ready: every active Distribution Place has a valid, unique public code.');
        } else {
            $this->warn('Not ready. Run `places:backfill-public-codes --apply` for the missing ones,');
            $this->warn('and resolve any invalid or duplicated code by hand before doing so.');
        }

        return self::SUCCESS;
    }

    /**
     * @param  list<int>  $ids
     * @return list<string>
     */
    private function sample(array $ids): array
    {
        $shown = array_map(static fn (int $id): string => '#'.$id, array_slice($ids, 0, 25));
        if (count($ids) > 25) {
            $shown[] = sprintf('… and %d more', count($ids) - 25);
        }

        return $shown;
    }
}
