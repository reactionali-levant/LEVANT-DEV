<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Console\Commands;

use App\Modules\Accounts\Services\Billing\BillingAccountBackfillService;
use App\Modules\Accounts\Services\Billing\BillingBackfillPlan;
use App\Modules\Accounts\Services\Billing\BillingCapacityReport;
use App\Platform\Audit\AuditLogger;
use Illuminate\Console\Command;
use InvalidArgumentException;

/**
 * Brings `billing_account` into line with the owner's canonical mapping.
 *
 * The gate on Task 1: the allocator must not be wired to anything until the
 * column reflects reality, because a capacity count over stale data is a count
 * of what we happen to know.
 *
 * Dry-run by default, like every other backfill here — run it without
 * `--apply`, read what it would change, run it again with `--apply`. Without
 * that flag nothing is written: no row, no audit event.
 *
 * All-or-nothing on purpose. Any unknown account, malformed value, duplicate or
 * allocation in flight refuses the entire batch, because this is a one-time
 * authoritative reconciliation and a partial apply leaves a mixed truth state
 * that makes the capacity analysis it exists to enable less trustworthy, not
 * more.
 *
 * A blank billing cell is NOT one of those. The file lists every account number
 * by design and many have no mailbox in the workbook yet, so a blank row simply
 * carries no mapping: it is counted, named in the summary and skipped whole.
 * It never clears an existing value.
 */
final class BackfillBillingAccountsCommand extends Command
{
    /** Enough to see the shape of the change without paging thousands of lines. */
    private const PREVIEW = 20;

    protected $signature = 'accounts:backfill-billing-accounts
        {file : a CSV with exactly the columns account_number,billing_account}
        {--apply : actually write; without this the command only reports what it would do}
        {--json : machine-readable output}';

    protected $description = 'Reconcile billing_account from a derived CSV. Dry-run unless --apply is given.';

    public function handle(
        BillingAccountBackfillService $backfill,
        BillingCapacityReport $capacity,
        AuditLogger $audit,
    ): int {
        $path = (string) $this->argument('file');

        try {
            $plan = $backfill->plan($path);
        } catch (InvalidArgumentException $e) {
            // Structural: the file is not this artifact, so there is no per-row
            // report to give and nothing to review.
            $this->error("The file was refused: {$e->getMessage()}");

            return self::FAILURE;
        }

        $this->option('json') ? $this->renderJson($plan) : $this->render($plan);

        if ($plan->isBlocked()) {
            if ($this->option('apply')) {
                // A refused production reconciliation is itself worth a record.
                $audit->success('accounts', 'billing_account.backfill_refused', null, [
                    'source' => 'cli',
                    ...$plan->counts(),
                ]);
            }

            if (! $this->option('json')) {
                $this->error('Nothing was written. Every problem above has to be fixed in the file first.');
            }

            return self::FAILURE;
        }

        if (! $this->option('apply')) {
            if (! $this->option('json')) {
                $this->comment('Dry run — nothing was written. Re-run with --apply to write it.');
            }

            return self::SUCCESS;
        }

        try {
            $written = $backfill->apply($plan);
        } catch (InvalidArgumentException $e) {
            $this->error("The apply was abandoned and nothing was written: {$e->getMessage()}");

            return self::FAILURE;
        }

        $audit->success('accounts', 'billing_account.backfill_applied', null, [
            // No authenticated actor exists on this path and one is not
            // invented — the same shape `accounts:purge-operational-data` uses.
            'source' => 'cli',
            ...$plan->counts(),
        ]);

        if (! $this->option('json')) {
            $this->info("Wrote {$written} billing account(s).");
            $this->capacitySummary($capacity);
        }

        return self::SUCCESS;
    }

    private function render(BillingBackfillPlan $plan): void
    {
        $mode = $this->option('apply') ? 'APPLY' : 'DRY RUN';
        $this->line("Billing account backfill — {$mode}");
        $this->line("File: {$plan->fileName}  sha256: {$plan->fileHash}");
        $this->newLine();

        $counts = $plan->counts();
        foreach ([
            'Rows read' => $counts['rows_read'],
            // Named rather than folded into "invalid": the file lists every
            // account by design, and most of the blank ones simply have no
            // mailbox in the workbook yet. `changed + unchanged` accounts for
            // exactly `Rows with billing`.
            'Rows with billing' => $counts['rows_with_billing'],
            'Skipped blank billing' => $counts['skipped_blank'],
            'Matched accounts' => $counts['matched'],
            'Changed' => $counts['changed'],
            'Unchanged' => $counts['unchanged'],
            'Unknown' => $counts['unknown'],
            'Invalid' => $counts['invalid'],
            'Duplicates' => $counts['duplicates'],
            'Reservation conflicts' => $counts['reservation_conflicts'],
        ] as $label => $value) {
            $this->line(str_pad($label.':', 27).$value);
        }

        if ($plan->changes !== []) {
            $this->newLine();
            $this->line($this->option('apply') ? 'CHANGING:' : 'WOULD CHANGE:');
            foreach (array_slice($plan->changes, 0, self::PREVIEW) as $change) {
                $from = $change['from'] ?? '<empty>';
                $this->line("  {$change['account_number']}: {$from} -> {$change['to']}");
            }
            $this->remainder(count($plan->changes));
        }

        if ($plan->errors !== []) {
            $this->newLine();
            $this->line('ERRORS:');
            foreach (array_slice($plan->errors, 0, self::PREVIEW) as $error) {
                $number = $error['account_number'] ?? '<empty>';
                $this->line("  row {$error['row']}: {$error['code']} ({$number})");
            }
            $this->remainder(count($plan->errors));
        }
    }

    private function remainder(int $total): void
    {
        if ($total > self::PREVIEW) {
            $this->line('  … and '.($total - self::PREVIEW).' more (use --json for all of them)');
        }
    }

    private function renderJson(BillingBackfillPlan $plan): void
    {
        $this->line((string) json_encode([
            'applied' => false,
            'blocked' => $plan->isBlocked(),
            ...$plan->counts(),
            'changes' => $plan->changes,
            'errors' => $plan->errors,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    /**
     * The point of the whole exercise, printed where it is read.
     *
     * Reuses the Task 1 census rather than re-deriving anything — this is the
     * first moment the capacity numbers mean something, and the operator should
     * not have to remember to go and look.
     */
    private function capacitySummary(BillingCapacityReport $capacity): void
    {
        $report = $capacity->build();
        $full = 0;
        $mailboxes = 0;
        foreach ($report['families'] as $family) {
            foreach ($family as $row) {
                $mailboxes++;
                if ($row['state'] !== BillingCapacityReport::STATE_AVAILABLE) {
                    $full++;
                }
            }
        }

        $this->newLine();
        $this->line('Capacity after backfill');
        $this->line('  Billing days:        '.count($report['families']));
        $this->line("  Mailboxes:           {$mailboxes}");
        $this->line("  Full or over:        {$full}");
        $this->line('  Over capacity:       '.count($report['over_capacity']));
        $this->line('  Unreadable values:   '.count($report['non_canonical']));
        $this->line("  Accounts with none:  {$report['unassigned']}");
        $this->newLine();
        $this->comment('Full table: php artisan accounts:billing-capacity');
    }
}
