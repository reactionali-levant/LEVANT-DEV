<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Console\Commands;

use App\Modules\Accounts\Services\EntityPublicCodeService;
use Illuminate\Console\Command;

/**
 * Gives existing Entities their public codes.
 *
 * The exact counterpart of `places:backfill-public-codes`, and it exists
 * because the migration that added `entities.public_code` shipped without one.
 * The column arrives nullable and the model fills it for rows created
 * afterwards; every Entity that predates the migration has none, and on
 * production that is all of them. Without this command the only way to run the
 * backfill on a server would be a REPL, which is not a deployment step anybody
 * should be asked to take.
 *
 * Deliberately not part of the migration itself. A migration that generated a
 * code for every row would write the whole table inside a deployment window,
 * with nothing reviewed beforehand and nothing to roll back to. This is the
 * explicit step instead: run it without `--apply`, read the counts, run it
 * again with `--apply`.
 *
 * Without `--apply` nothing is written — no row, no audit event.
 *
 * A row carrying a malformed code is counted and left alone rather than
 * repaired. That is a conflict somebody has to look at, and overwriting it
 * would destroy the evidence of how it got there.
 */
final class BackfillEntityPublicCodesCommand extends Command
{
    protected $signature = 'entities:backfill-public-codes
        {--apply : actually write the codes; without this the command only reports what it would do}
        {--json : machine-readable output}';

    protected $description = 'Assign public codes to Entities that have none. Dry-run unless --apply is given.';

    public function handle(EntityPublicCodeService $codes): int
    {
        $apply = (bool) $this->option('apply');
        $result = $codes->backfill($apply);

        if ($this->option('json')) {
            $this->line((string) json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

            return self::SUCCESS;
        }

        if (! $apply) {
            $this->info(sprintf('Dry run. %d Entity/Entities would receive a code.', $result['candidates']));
            if ($result['invalid'] > 0) {
                $this->warn(sprintf('  %d row(s) already hold a malformed code and are left alone.', $result['invalid']));
            }
            $this->line('');
            $this->warn('Nothing was written. Re-run with --apply to assign them.');

            return self::SUCCESS;
        }

        $this->info(sprintf('Assigned %d code(s).', $result['assigned']));
        if ($result['invalid'] > 0) {
            $this->warn(sprintf('  %d row(s) hold a malformed code and were not touched.', $result['invalid']));
        }
        $this->line('');
        $this->info('Run `php artisan entities:verify-public-codes` to confirm the estate is ready.');

        return self::SUCCESS;
    }
}
