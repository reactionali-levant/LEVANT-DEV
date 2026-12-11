<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Console\Commands;

use App\Modules\Accounts\Services\DistributionPlacePublicCodeService;
use Illuminate\Console\Command;

/**
 * Gives existing Distribution Places their public codes.
 *
 * Deliberately not part of the schema migration. A migration that generated a
 * code for every row would write the whole table during a deployment window,
 * with nothing reviewed beforehand and nothing to roll back to afterwards. This
 * is the explicit, reviewable step instead: run it without `--apply` first,
 * read the counts, then run it again with `--apply`.
 *
 * Without `--apply` nothing is written — no row, no audit event.
 *
 * It refuses to write while an invalid or duplicated code exists anywhere in
 * the table. Filling in around a conflict would let the run report success and
 * leave the operator believing the estate was healthy.
 */
final class BackfillDistributionPlacePublicCodesCommand extends Command
{
    protected $signature = 'places:backfill-public-codes
        {--apply : actually write the codes; without this the command only reports what it would do}
        {--json : machine-readable output}';

    protected $description = 'Assign public codes to Distribution Places that have none. Dry-run unless --apply is given.';

    public function handle(DistributionPlacePublicCodeService $codes): int
    {
        $apply = (bool) $this->option('apply');
        $result = $codes->backfill($apply);

        if ($this->option('json')) {
            $this->line((string) json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

            return $result['blocked'] ? self::FAILURE : self::SUCCESS;
        }

        if ($result['report']['migration_pending'] ?? false) {
            $this->error('distribution_places.public_code does not exist yet.');
            $this->warn('Run `php artisan migrate --force` before backfilling.');

            return self::FAILURE;
        }

        if ($result['blocked']) {
            $this->error('Refusing to write: the table already contains a code that is invalid or duplicated.');
            foreach ($result['report']['invalid'] as $row) {
                $this->error(sprintf('  place #%d has an invalid code [%s]', $row['id'], $row['reason']));
            }
            foreach ($result['report']['duplicates'] as $row) {
                $this->error(sprintf('  code %s is held by places: %s', $row['code'], implode(', ', $row['ids'])));
            }
            $this->line('');
            $this->warn('Resolve these first. Assigning codes around a conflict would hide it.');

            return self::FAILURE;
        }

        if (! $apply) {
            $this->info(sprintf('Dry run. %d Distribution Place(s) would receive a code.', $result['candidates']));
            $this->line(sprintf('  active without a code:   %d', count($result['report']['active_missing'])));
            $this->line(sprintf('  inactive without a code: %d', count($result['report']['inactive_missing'])));
            $this->line('');
            $this->warn('Nothing was written. Re-run with --apply to assign them.');

            return self::SUCCESS;
        }

        $this->info(sprintf('Assigned %d code(s).', $result['assigned']));
        if ($result['skipped'] > 0) {
            // Not an error. Something else gave those rows a code between the
            // id list and the write — an ordinary creation, or a concurrent run.
            $this->line(sprintf('  %d row(s) already had one by the time they were locked.', $result['skipped']));
        }
        $this->line('');
        $this->info($result['report']['ready']
            ? 'Every active Distribution Place now has a valid, unique public code.'
            : 'Some active places still have no code. Run `places:verify-public-codes` for detail.');

        return self::SUCCESS;
    }
}
