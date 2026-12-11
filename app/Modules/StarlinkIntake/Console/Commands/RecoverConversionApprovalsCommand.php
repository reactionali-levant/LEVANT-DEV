<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Console\Commands;

use App\Modules\StarlinkIntake\Services\Conversion\ConversionApprovalDeliveryService;
use Illuminate\Console\Command;
use Throwable;

/**
 * Sends the Supervisor cards a conversion still owes: pending ones nobody
 * sent, failed ones within the retry limit and backoff, and abandoned
 * `sending` leases (marked uncertain, never re-sent).
 *
 * Its own command beside `intake:activation-recover`, not a type inside it:
 * that one does nothing while the activation workflow is off, and conversion
 * approvals have nothing to do with activation — a Supervisor must get the card
 * whatever that flag says. Same shape: bounded, idempotent, a dry run, safe
 * aggregate counters, scheduled every five minutes without overlap.
 */
final class RecoverConversionApprovalsCommand extends Command
{
    protected $signature = 'intake:conversion-approvals-recover
                            {--dry-run : Inspect eligible cards without mutation or Telegram sends}
                            {--limit=100 : Maximum cards per run}';

    protected $description = 'Deliver, retry or settle owed conversion approval cards (bounded, idempotent).';

    public function handle(ConversionApprovalDeliveryService $cards): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $limit = min(500, max(1, (int) $this->option('limit')));

        try {
            $summary = $cards->recover($limit, $dryRun);
        } catch (Throwable $e) {
            report($e);
            $this->error('conversion_approvals: application_failure');

            return self::FAILURE;
        }

        $this->line('conversion_approvals: '.($dryRun ? 'dry_run' : 'completed'));
        $this->line('examined: '.$summary['examined']);
        $this->line('changed: '.$summary['changed']);

        return self::SUCCESS;
    }
}
