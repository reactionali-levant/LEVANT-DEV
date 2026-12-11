<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Console\Commands;

use App\Modules\StarlinkIntake\Services\Identity\IdentityBackfillService;
use Illuminate\Console\Command;

/**
 * Read-only picture of how far the identity migration has got.
 *
 * Run it before the backfill to see what will be linked, and after every repair
 * to see what is left. It writes nothing and exits zero regardless of what it
 * finds — reporting is not the same as verifying, and
 * `users:verify-assignments` is the one that gates a cutover.
 */
final class ReportPlatformIdentitiesCommand extends Command
{
    protected $signature = 'intake:report-platform-identities {--json : machine-readable output}';

    protected $description = 'Read-only report of which intake senders and supervisors are linked to platform users.';

    public function handle(IdentityBackfillService $identities): int
    {
        $report = $identities->report();

        if ($this->option('json')) {
            $this->line((string) json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

            return self::SUCCESS;
        }

        foreach (['senders', 'supervisors'] as $kind) {
            $section = $report[$kind];
            $this->info(sprintf(
                '%s: %d total, %d linked, %d safely matchable, %d conflicting%s.',
                ucfirst($kind),
                $section['total'],
                $section['linked'],
                count($section['matchable']),
                count($section['conflicts']),
                isset($section['incomplete']) ? sprintf(', %d incomplete', count($section['incomplete'])) : '',
            ));

            foreach ($section['conflicts'] as $conflict) {
                $this->warn(sprintf('  conflict  #%d [%s]', $conflict['record_id'], $conflict['reason']));
            }
            foreach ($section['incomplete'] ?? [] as $incomplete) {
                $this->line(sprintf('  incomplete #%d [%s]', $incomplete['record_id'], $incomplete['reason']));
            }
        }

        if (count($report['senders']['matchable']) > 0 || count($report['supervisors']['matchable']) > 0) {
            $this->line('');
            $this->info('Apply the safe matches with: intake:backfill-platform-identities --apply');
            $this->comment('A linked sender still needs an entity assigned by hand — it cannot be inferred.');
        }

        return self::SUCCESS;
    }
}
