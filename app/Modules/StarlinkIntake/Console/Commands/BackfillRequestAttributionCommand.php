<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Console\Commands;

use App\Modules\StarlinkIntake\Services\EntityBound\RequestAttributionService;
use Illuminate\Console\Command;

/**
 * Attributes historical requests to the platform user who filed them.
 *
 * Dry-run unless `--apply`: without it nothing is written, not a row and not an
 * audit event. Idempotent — only unattributed rows are considered, so a second
 * run changes nothing.
 *
 * The only evidence used is an exact chat-id match through `intake_senders`.
 * A row that cannot be resolved that way stays null, because an unattributed
 * request is a smaller problem than a misattributed one.
 *
 * Nothing about a request's state is touched, and no Telegram message is sent.
 */
final class BackfillRequestAttributionCommand extends Command
{
    protected $signature = 'intake:backfill-request-attribution
        {--apply : actually write; without this the command only reports what it would do}
        {--json : machine-readable output}';

    protected $description = 'Attribute historical intake submissions to their platform user. Dry-run unless --apply.';

    public function handle(RequestAttributionService $attribution): int
    {
        $apply = (bool) $this->option('apply');
        $result = $attribution->backfill($apply);

        if ($this->option('json')) {
            $this->line((string) json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

            return $result['migration_pending'] ? self::FAILURE : self::SUCCESS;
        }

        if ($result['migration_pending']) {
            $this->error('intake_submissions.created_by_user_id does not exist yet.');
            $this->warn('Run `php artisan migrate --force` before backfilling.');

            return self::FAILURE;
        }

        if (! $apply) {
            $this->info(sprintf('Dry run. %d submission(s) have no attribution.', $result['candidates']));
            $this->line(sprintf('  %d cannot be resolved exactly and would stay null.', $result['unresolved']));
            $this->line('');
            $this->warn('Nothing was written. Re-run with --apply.');

            return self::SUCCESS;
        }

        $this->info(sprintf('Attributed %d submission(s).', $result['attributed']));
        if ($result['unresolved'] > 0) {
            $this->line(sprintf('  %d remain unattributed and are still fully readable.', $result['unresolved']));
        }

        return self::SUCCESS;
    }
}
