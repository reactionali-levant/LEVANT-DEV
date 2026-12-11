<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Console\Commands;

use App\Modules\StarlinkIntake\Services\EntityBound\RequestAttributionService;
use Illuminate\Console\Command;

/**
 * How many historical requests can be attributed to a platform user, and why
 * the rest cannot.
 *
 * Read-only, always exits zero: this reports, it does not judge. Ids and
 * machine-readable reasons only — no label, no customer name, no request
 * contents, no Telegram id.
 */
final class ReportRequestAttributionCommand extends Command
{
    protected $signature = 'intake:report-request-attribution {--json : machine-readable output}';

    protected $description = 'Read-only report on which intake submissions can be attributed to a platform user.';

    public function handle(RequestAttributionService $attribution): int
    {
        $report = $attribution->report();

        if ($this->option('json')) {
            $this->line((string) json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

            return self::SUCCESS;
        }

        if ($report['migration_pending']) {
            $this->error('intake_submissions.created_by_user_id does not exist yet — run `php artisan migrate --force` first.');

            return self::SUCCESS;
        }

        $this->info(sprintf('Submissions: %d', $report['total']));
        $this->line(sprintf('  already attributed:  %d', $report['attributed']));
        $this->line(sprintf('  resolvable exactly:  %d', $report['resolvable']));
        $this->line(sprintf('  unresolvable:        %d', count($report['unresolved'])));

        $reasons = [];
        foreach ($report['unresolved'] as $row) {
            $reasons[$row['reason']] = ($reasons[$row['reason']] ?? 0) + 1;
        }
        foreach ($reasons as $reason => $count) {
            $this->warn(sprintf('  %-38s %d', $reason, $count));
        }

        $this->line('');
        $this->line('Unresolvable rows stay null and remain fully readable. They are');
        $this->line('never guessed from a label, a customer name or request contents.');

        return self::SUCCESS;
    }
}
