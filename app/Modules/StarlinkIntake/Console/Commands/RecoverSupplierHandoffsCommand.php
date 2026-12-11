<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Console\Commands;

use App\Modules\StarlinkIntake\Services\SupplierHandoff\SupplierHandoffDeliveryService;
use App\Modules\StarlinkIntake\Services\SupplierHandoff\SupplierHandoffService;
use Illuminate\Console\Command;
use Throwable;

/**
 * Sends what supplier handoffs still owe — the supplier's card, the
 * Operator's notice and the requester's completion message: pending rows
 * nobody sent, failed ones within the retry limit and backoff, and abandoned
 * `sending` leases (marked uncertain, never re-sent). Then releases «❌» notes a supplier
 * opened and walked away from, so the slot is free for their next one.
 *
 * Its own command, like `intake:conversion-approvals-recover`: a handoff has
 * nothing to do with the activation workflow's flag. Bounded, idempotent, a
 * dry run, safe aggregate counters, scheduled every five minutes without
 * overlap.
 */
final class RecoverSupplierHandoffsCommand extends Command
{
    protected $signature = 'intake:supplier-handoffs-recover
                            {--dry-run : Inspect eligible deliveries without mutation or Telegram sends}
                            {--limit=100 : Maximum deliveries per run}';

    protected $description = 'Deliver, retry or settle owed supplier handoff messages, and release expired notes (bounded, idempotent).';

    public function handle(SupplierHandoffDeliveryService $deliveries, SupplierHandoffService $handoffs): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $limit = min(500, max(1, (int) $this->option('limit')));

        try {
            $summary = $deliveries->recover($limit, $dryRun);
            $released = $dryRun ? 0 : $handoffs->releaseExpiredNotes();
        } catch (Throwable $e) {
            report($e);
            $this->error('supplier_handoffs: application_failure');

            return self::FAILURE;
        }

        $this->line('supplier_handoffs: '.($dryRun ? 'dry_run' : 'completed'));
        $this->line('examined: '.$summary['examined']);
        $this->line('changed: '.$summary['changed']);
        $this->line('notes_released: '.$released);

        return self::SUCCESS;
    }
}
