<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Console\Commands;

use App\Modules\StarlinkIntake\Services\ReactivationPayment\ReactivationPaymentDeliveryService;
use Illuminate\Console\Command;
use Throwable;

/**
 * Sends what reactivation payment follow-ups still owe — the supplier's card
 * and the owning Operator's notice: pending rows nobody sent, failed ones
 * within the retry limit and backoff, and abandoned `sending` leases (marked
 * uncertain, never re-sent).
 *
 * It only DELIVERS. It never creates a follow-up, never completes one and
 * never reads Starlink: a Telegram outage changes when the supplier hears,
 * never what is owed. Its own command, like
 * `intake:supplier-handoffs-recover`, because a follow-up depends on no
 * workflow flag. Bounded, idempotent, a dry run, safe aggregate counters,
 * scheduled every five minutes without overlap.
 */
final class RecoverReactivationPaymentsCommand extends Command
{
    protected $signature = 'intake:reactivation-payments-recover
                            {--dry-run : Inspect eligible deliveries without mutation or Telegram sends}
                            {--limit=100 : Maximum deliveries per run}';

    protected $description = 'Deliver, retry or settle owed reactivation payment messages (bounded, idempotent).';

    public function handle(ReactivationPaymentDeliveryService $deliveries): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $limit = min(500, max(1, (int) $this->option('limit')));

        try {
            $summary = $deliveries->recover($limit, $dryRun);
        } catch (Throwable $e) {
            report($e);
            $this->error('reactivation_payments: application_failure');

            return self::FAILURE;
        }

        $this->line('reactivation_payments: '.($dryRun ? 'dry_run' : 'completed'));
        $this->line('examined: '.$summary['examined']);
        $this->line('changed: '.$summary['changed']);

        return self::SUCCESS;
    }
}
