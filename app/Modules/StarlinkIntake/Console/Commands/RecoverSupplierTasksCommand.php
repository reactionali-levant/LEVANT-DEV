<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Console\Commands;

use App\Modules\StarlinkIntake\Services\SupplierTask\SupplierTaskDeliveryService;
use App\Modules\StarlinkIntake\Services\SupplierTask\SupplierTaskService;
use Illuminate\Console\Command;
use Throwable;

/**
 * Sends what supplier tasks still owe — the supplier's card and the
 * requesting Operator's notice: pending rows nobody sent, failed ones within
 * the retry limit and backoff, and abandoned `sending` leases (marked
 * uncertain, never re-sent). Then releases «❌» reasons a supplier opened and
 * walked away from, so the slot is free for their next one.
 *
 * Its own command, like `intake:supplier-handoffs-recover`: bounded,
 * idempotent, a dry run, safe aggregate counters, scheduled every five
 * minutes without overlap.
 */
final class RecoverSupplierTasksCommand extends Command
{
    protected $signature = 'intake:supplier-tasks-recover
                            {--dry-run : Inspect eligible deliveries without mutation or Telegram sends}
                            {--limit=100 : Maximum deliveries per run}';

    protected $description = 'Deliver, retry or settle owed supplier task messages, and release expired reasons (bounded, idempotent).';

    public function handle(SupplierTaskDeliveryService $deliveries, SupplierTaskService $tasks): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $limit = min(500, max(1, (int) $this->option('limit')));

        try {
            $summary = $deliveries->recover($limit, $dryRun);
            $released = $dryRun ? 0 : $tasks->releaseExpiredNotes();
        } catch (Throwable $e) {
            report($e);
            $this->error('supplier_tasks: application_failure');

            return self::FAILURE;
        }

        $this->line('supplier_tasks: '.($dryRun ? 'dry_run' : 'completed'));
        $this->line('examined: '.$summary['examined']);
        $this->line('changed: '.$summary['changed']);
        $this->line('notes_released: '.$released);

        return self::SUCCESS;
    }
}
