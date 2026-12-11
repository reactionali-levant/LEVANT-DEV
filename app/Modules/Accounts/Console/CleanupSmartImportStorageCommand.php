<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Console;

use App\Modules\Accounts\Services\SmartImport\SmartImportStorageService;
use Illuminate\Console\Command;

/**
 * Reports and prunes import preview storage.
 *
 * Dry-run by default. `--apply` is the only thing that deletes, because a
 * destructive default is one somebody eventually runs by accident.
 *
 * This exists alongside `accounts:cleanup-imports` rather than inside it. That
 * command prunes on the *expiry* path — it removes what has aged out. This one
 * reconciles disk against database and removes what aged out while nobody was
 * looking: artifacts whose batch row is already gone, uploads with no batch, and
 * anything left by a run that died before its own cleanup.
 */
final class CleanupSmartImportStorageCommand extends Command
{
    protected $signature = 'accounts:cleanup-smart-import-storage
                            {--apply : Actually delete. Without this the command only reports.}
                            {--limit=500 : Maximum references examined in one run.}
                            {--json : Machine-readable output.}';

    protected $description = 'Report and prune orphaned Smart Import preview uploads and row artifacts.';

    public function handle(SmartImportStorageService $storage): int
    {
        $apply = (bool) $this->option('apply');
        $limit = max(1, (int) $this->option('limit'));

        $before = $storage->scan();
        $pruned = $storage->prune($apply, $limit);
        $stuck = $storage->stuckBatches();

        if ($this->option('json')) {
            $this->line((string) json_encode([
                'scan' => $before,
                'pruned' => $pruned,
                'stuck_batches' => $stuck,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return $stuck === [] ? self::SUCCESS : self::FAILURE;
        }

        $this->line('Preview storage');
        $this->line('  uploads              '.$before['uploads']);
        $this->line('  row artifacts        '.$before['artifacts']);
        $this->line('  total bytes          '.number_format($before['bytes']));
        $this->line('  oldest file          '.($before['oldest_iso'] ?? '—'));
        $this->line('  orphan artifacts     '.$before['orphan_artifacts']);
        $this->line('  orphan uploads       '.$before['orphan_uploads']);
        $this->line('  pending w/o artifact '.$before['batches_without_artifact']);
        $this->line('  expired pending      '.$before['expired_pending']);
        $this->line('  stuck processing     '.$before['stuck_processing']);

        $this->newLine();
        $this->line($apply ? 'Pruned' : 'Would prune (dry run — pass --apply to delete)');
        $this->line('  orphan artifacts     '.$pruned['orphan_artifacts']);
        $this->line('  orphan uploads       '.$pruned['orphan_uploads']);
        $this->line('  retired batch files  '.$pruned['retired_batch_files']);
        $this->line('  bytes                '.number_format($pruned['bytes']));
        $this->line('  references examined  '.$pruned['examined'].' of a '.$limit.' limit');

        if ($stuck !== []) {
            $this->newLine();
            // Reported, never deleted. A stuck batch means a worker died mid-apply;
            // the rows it already wrote are real, and its journal is what makes
            // them reversible. Removing it would destroy the only record of both.
            $this->warn('Stuck imports needing a human decision:');
            foreach ($stuck as $batch) {
                $this->line(sprintf(
                    '  %s  stalled %d min at chunk %d',
                    substr($batch['reference'], 0, 12).'…',
                    $batch['minutes'],
                    $batch['chunks'],
                ));
            }

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
