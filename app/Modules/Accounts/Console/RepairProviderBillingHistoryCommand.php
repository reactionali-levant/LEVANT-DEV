<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Console;

use App\Models\User;
use App\Modules\Accounts\Models\ProviderBillingEntry;
use App\Modules\Accounts\Services\ProviderBilling\Repair\ProviderBillingRepairPlanner;
use App\Modules\Accounts\Services\ProviderBilling\Repair\ProviderBillingRepairService;
use App\Modules\Accounts\Services\ProviderBilling\Repair\RepairDecision;
use Illuminate\Console\Command;
use Throwable;

/**
 * Step 3 of the one-off historical repair: plan it, show it, then maybe do it.
 *
 * ## Dry run is the default and cannot be skipped by accident
 *
 * Without `--apply` this reads, plans, prints and writes a report — and touches
 * no row. With `--apply` it additionally demands the operator type
 * `REPAIR <n>`, where `n` is the number of rows the plan actually proved.
 * Anything else aborts, including a number that is merely close: if the count
 * has moved since the summary was printed, the operator is looking at a
 * different plan than the one they are approving.
 *
 * ## Only proven rows are written
 *
 * Everything else — ambiguous, not found, conflict, manual review — is
 * reported and left exactly as it was. In particular a row this pass could not
 * identify stays `legacy`, which means "old and not yet proven", rather than
 * being downgraded to `unavailable`, which would assert that no attribution
 * exists.
 */
final class RepairProviderBillingHistoryCommand extends Command
{
    protected $signature = 'provider-billing:repair
        {--snapshots= : the collector output (default storage/app/private/provider-billing-repair/snapshots.json)}
        {--report= : where to write the CSV report (default …/report-<timestamp>.csv)}
        {--actor= : id or email of the user the audit records; required with --apply}
        {--apply : actually write the proven repairs. Requires typed confirmation}';

    protected $description = 'Plan (and optionally apply) the one-off historical Provider Billing attribution repair';

    public function handle(
        ProviderBillingRepairPlanner $planner,
        ProviderBillingRepairService $repairs,
    ): int {
        $snapshotPath = $this->pathOption('snapshots', 'snapshots.json');
        if (! is_file($snapshotPath)) {
            $this->error("No collector output at {$snapshotPath}.");
            $this->line('Run provider-billing:repair-export, then the local collector, then this.');

            return self::FAILURE;
        }

        $snapshots = json_decode((string) file_get_contents($snapshotPath), true);
        if (! is_array($snapshots) || ! is_array($snapshots['accounts'] ?? null)) {
            $this->error('The collector output is not readable — expected {"accounts": {ACC: {payments, invoices}}}.');

            return self::FAILURE;
        }

        $byAcc = $snapshots['accounts'];
        $apply = (bool) $this->option('apply');

        $actor = null;
        if ($apply) {
            $actor = $this->resolveActor();
            if ($actor === null) {
                return self::FAILURE;
            }
        }

        /*
         * Every payment any CURRENT entry already records.
         *
         * Read once, up front, and added to as the pass proceeds — so two
         * legacy rows on one ACC can never both be repaired onto one payment.
         * Without this each would "uniquely" match it and one real payment
         * would end up recorded twice.
         */
        $claimed = ProviderBillingEntry::query()
            ->current()
            ->whereNotNull('provider_payment_public_id')
            ->pluck('provider_payment_public_id')
            ->filter()
            ->values()
            ->all();

        $rows = [];
        $counts = [];
        $proven = [];

        ProviderBillingEntry::query()
            ->current()
            ->where('invoice_attribution_state', ProviderBillingEntry::ATTRIBUTION_LEGACY)
            ->orderBy('id')
            ->chunk(200, function ($entries) use (
                $planner, &$rows, &$counts, &$proven, &$claimed, $byAcc
            ): void {
                foreach ($entries as $entry) {
                    $acc = (string) $entry->acc_snapshot;
                    $snapshot = is_array($byAcc[$acc] ?? null) ? $byAcc[$acc] : ['payments' => [], 'invoices' => []];

                    $decision = $planner->plan($entry, $snapshot, $claimed);

                    $counts[$decision->result] = ($counts[$decision->result] ?? 0) + 1;
                    $rows[] = $this->reportRow($entry, $decision);

                    if ($decision->isRepairable()) {
                        // Claimed the moment it is planned, not when it is
                        // written: the next row in this same pass must not be
                        // able to plan onto the same payment.
                        $claimed[] = $decision->paymentPublicId;
                        $proven[] = [$entry->getKey(), $decision];
                    }
                }
            });

        $this->summarise($counts, count($rows));
        $this->table(
            ['entry', 'ACC', 'was due', 'repaired to', 'payment', 'paid at', 'invoices', 'result'],
            array_map(fn (array $r): array => [
                $r['entry_public_id'],
                $r['acc'],
                $r['previous_due_date'],
                $r['repaired_due_date'] ?: '—',
                $r['provider_payment_public_id'] ?: '—',
                $r['provider_payment_date'] ?: '—',
                $r['invoice_numbers'] ?: '—',
                $r['result'],
            ], $rows),
        );

        $reportPath = $this->writeReport($rows);
        $this->line("Report: {$reportPath}");

        if (! $apply) {
            $this->newLine();
            $this->info('Dry run — nothing was written. Re-run with --apply --actor=<email> to repair.');

            return self::SUCCESS;
        }

        if ($proven === []) {
            $this->warn('Nothing is proven repairable. No changes made.');

            return self::SUCCESS;
        }

        $expected = 'REPAIR '.count($proven);
        $typed = (string) $this->ask("Type \"{$expected}\" to write these repairs");
        if ($typed !== $expected) {
            $this->error('Aborted — nothing was written.');

            return self::FAILURE;
        }

        $written = 0;
        foreach ($proven as [$key, $decision]) {
            $entry = ProviderBillingEntry::query()->find($key);
            if ($entry === null) {
                continue;
            }

            try {
                $repairs->apply($actor, $entry, $decision);
                $written++;
            } catch (Throwable $e) {
                // One row's failure is not the batch's. Each repair is its own
                // transaction, so the rest stay valid and this one stays legacy.
                $this->error("{$entry->public_id}: {$e->getMessage()}");
            }
        }

        $this->info("Repaired {$written} of ".count($proven).' proven rows.');

        return self::SUCCESS;
    }

    /** @param array<string,int> $counts */
    private function summarise(array $counts, int $total): void
    {
        $this->newLine();
        $this->line("Total legacy rows: {$total}");
        foreach ([
            RepairDecision::REPAIRED => 'Exact repairable',
            RepairDecision::ALREADY_REPAIRED => 'Already repaired',
            RepairDecision::AMBIGUOUS => 'Ambiguous',
            RepairDecision::PAYMENT_NOT_FOUND => 'Payment not found',
            RepairDecision::INVOICE_NOT_FOUND => 'Invoice not found',
            RepairDecision::CONFLICT => 'Conflict',
            RepairDecision::MANUAL_REVIEW => 'Manual review',
        ] as $key => $label) {
            $this->line(sprintf('  %-20s %d', $label.':', $counts[$key] ?? 0));
        }
        $this->newLine();
    }

    /** @return array<string,string> */
    private function reportRow(ProviderBillingEntry $entry, RepairDecision $decision): array
    {
        return [
            'entry_public_id' => (string) $entry->public_id,
            'acc' => (string) $entry->acc_snapshot,
            'previous_due_date' => (string) $entry->due_date?->toDateString(),
            'repaired_due_date' => (string) $decision->dueDate,
            'provider_payment_public_id' => (string) $decision->paymentPublicId,
            'provider_payment_date' => (string) $decision->paidAt?->toDateTimeString(),
            'invoice_numbers' => implode(' | ', array_column($decision->invoices, 'invoice_number')),
            'result' => $decision->result,
            'reason' => $decision->reason,
        ];
    }

    /** @param list<array<string,string>> $rows */
    private function writeReport(array $rows): string
    {
        $path = $this->pathOption('report', 'report-'.now()->format('Ymd-His').'.csv');
        @mkdir(dirname($path), 0o775, true);

        $handle = fopen($path, 'w');
        // The header names every column, so a report opened months later is
        // readable without this command.
        fputcsv($handle, [
            'entry_public_id', 'acc', 'previous_due_date', 'repaired_due_date',
            'provider_payment_public_id', 'provider_payment_date',
            'invoice_numbers', 'result', 'reason',
        ]);
        foreach ($rows as $row) {
            fputcsv($handle, array_values($row));
        }
        fclose($handle);

        return $path;
    }

    private function pathOption(string $name, string $default): string
    {
        $value = $this->option($name);

        return is_string($value) && $value !== ''
            ? $value
            : storage_path('app/private/provider-billing-repair/'.$default);
    }

    private function resolveActor(): ?User
    {
        $raw = $this->option('actor');
        if (! is_string($raw) || $raw === '') {
            $this->error('--actor is required with --apply: every repair is audited against a person.');

            return null;
        }

        $actor = ctype_digit($raw)
            ? User::query()->find((int) $raw)
            : User::query()->where('email', $raw)->first();

        if ($actor === null) {
            $this->error("No user matches --actor={$raw}.");
        }

        return $actor;
    }
}
