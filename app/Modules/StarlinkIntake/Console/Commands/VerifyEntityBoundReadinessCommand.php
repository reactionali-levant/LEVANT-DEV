<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Console\Commands;

use App\Modules\StarlinkIntake\Services\EntityBound\EntityBoundReadinessService;
use Illuminate\Console\Command;

/**
 * The gate to open before enabling entity-bound sender intake.
 *
 * Exits zero only when the estate is coherent: every active Distribution
 * Place has a valid unique public code, every Entity somebody may file for is
 * named by a code, and every active sender chat resolves to one platform user
 * with one usable entity assignment. An Entity with no Place is listed as a
 * notice and does not fail it — a Place is optional (owner, 2026-10-20).
 *
 * Read-only. It writes nothing, and it does not shell out to other Artisan
 * commands — it calls the same service the runtime does, so what this reports
 * and what the bot will actually do cannot disagree.
 *
 * Output is ids and machine-readable reasons. Never a name, an email, a
 * Telegram id, an account number or the contents of a request.
 */
final class VerifyEntityBoundReadinessCommand extends Command
{
    protected $signature = 'intake:verify-entity-bound-readiness {--json : machine-readable output}';

    protected $description = 'Read-only check that the estate can route sender requests by public code.';

    public function handle(EntityBoundReadinessService $readiness): int
    {
        // Deliberately the uncached report. A deployment gate that trusted a
        // cached "ready" from a minute ago would be checking the wrong thing.
        $report = $readiness->report();

        if ($this->option('json')) {
            $this->line((string) json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

            return $report['ready'] ? self::SUCCESS : self::FAILURE;
        }

        $this->info(sprintf('Distribution Places checked: %d', $report['places']['checked']));
        foreach ($report['places']['failures'] as $failure) {
            $this->error(sprintf(
                '  place %s: %s%s',
                isset($failure['distribution_place_id']) ? '#'.$failure['distribution_place_id'] : '—',
                $failure['reason'],
                isset($failure['detail']) ? ' ('.$failure['detail'].')' : '',
            ));
        }

        $this->info(sprintf('Entities checked: %d', $report['entities']['checked']));
        foreach ($report['entities']['failures'] as $failure) {
            $this->error(sprintf(
                '  entity %s: %s',
                isset($failure['entity_id']) ? '#'.$failure['entity_id'] : '—',
                $failure['reason'],
            ));
        }
        foreach ($report['entities']['notices'] as $notice) {
            // Informational: requests for this branch are filed with no Place.
            $this->line(sprintf('  entity #%d: %s (notice — not blocking)', $notice['entity_id'], $notice['reason']));
        }

        $this->info(sprintf('Active senders checked: %d', $report['senders']['checked']));
        foreach ($report['senders']['failures'] as $failure) {
            $this->error(sprintf('  sender #%d: %s', $failure['intake_sender_id'], $failure['reason']));
        }

        $this->line('');
        if ($report['ready']) {
            $this->info('Ready. Every active place and every routable entity has a code, and every active sender resolves to one entity.');
        } else {
            $this->warn('Not ready. Entity-bound intake must stay disabled until this exits zero.');

            // An empty estate fails for a reason none of the repair commands
            // below can address, so saying "run the backfill" would send an
            // operator after codes for records that do not exist. Places are
            // optional, so having none is not one of these reasons.
            if ($report['entities']['checked'] === 0) {
                $this->warn('No active Entity is assigned to anybody who files requests.');
            }
            if ($report['senders']['checked'] === 0) {
                $this->warn('There are no active senders. Invite one — the invitation creates the user, the sender and the entity assignment together.');
            }

            if ($report['places']['failures'] !== []) {
                $this->warn('Missing codes: `places:backfill-public-codes --apply`.');
            }
            if ($report['senders']['failures'] !== []) {
                $this->warn('Sender links: `intake:report-platform-identities` and the invitation flow.');
            }
        }

        return $report['ready'] ? self::SUCCESS : self::FAILURE;
    }
}
