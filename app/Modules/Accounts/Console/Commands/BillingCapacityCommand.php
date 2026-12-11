<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Console\Commands;

use App\Modules\Accounts\Services\Billing\BillingCapacityReport;
use App\Modules\Accounts\ValueObjects\BillingAccountKey;
use Illuminate\Console\Command;

/**
 * Read-only: what does each billing mailbox actually hold?
 *
 * The gate on the whole workstream. Production billing data is not yet
 * synchronised from the owner's workbook, so the allocator must not be wired to
 * the extension until this has been run against production and its output
 * compared with the extension's hand-maintained `BLOCKED_BILLING_EMAILS`.
 *
 * Reports three things the counts alone would hide: mailboxes already past the
 * ceiling (legacy data — the allocator never produces one), values the grammar
 * cannot read (reported, never rewritten), and how many accounts carry no
 * mailbox at all, which is the size of the backfill.
 *
 * Writes nothing. Not even a lapsed reservation gets settled here.
 */
final class BillingCapacityCommand extends Command
{
    protected $signature = 'accounts:billing-capacity
                            {--day= : one billing day (1-31; 29-31 are administered as 28)}
                            {--compare= : a file of billing mailboxes, one per line, to report occupancy for}
                            {--json : machine-readable output}';

    protected $description = 'Read-only census of billing-mailbox occupancy and capacity.';

    public function handle(BillingCapacityReport $report): int
    {
        $day = null;
        if ($this->option('day') !== null) {
            $day = BillingAccountKey::normalizeDay($this->option('day'));
            if ($day === null) {
                // Refused rather than reported as an empty family: "day 0 holds
                // nothing" reads like a fact, and it is a typo.
                $this->error('Unusable billing day. Give an integer 1-31.');

                return self::FAILURE;
            }
        }

        $comparison = null;
        if ($this->option('compare') !== null) {
            $entries = $this->readList((string) $this->option('compare'));
            if ($entries === null) {
                return self::FAILURE;
            }
            $comparison = $report->compare($entries);
        }

        $data = $report->build($day);
        if ($comparison !== null) {
            $data['comparison'] = $comparison;
        }

        if ($this->option('json')) {
            $this->line((string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        }

        $this->line("Capacity: {$data['capacity']} accounts per billing mailbox.");
        $this->newLine();

        if ($data['families'] === []) {
            $this->warn('No readable billing mailboxes found.');
        }

        foreach ($data['families'] as $familyDay => $mailboxes) {
            $this->line("Billing day {$familyDay}");
            $this->table(
                ['Billing', 'Accounts', 'Reservations', 'Effective', 'State'],
                array_map(
                    static fn (string $mailbox, array $row): array => [
                        $mailbox,
                        $row['accounts'],
                        $row['reservations'],
                        $row['effective'],
                        $row['state'],
                    ],
                    array_keys($mailboxes),
                    $mailboxes,
                ),
            );
        }

        if ($data['over_capacity'] !== []) {
            $this->newLine();
            $this->warn('Over capacity — these already hold more than the ceiling and must never receive another account:');
            foreach ($data['over_capacity'] as $mailbox => $count) {
                $this->line("  {$mailbox}: {$count}");
            }
        }

        if ($data['non_canonical'] !== []) {
            $this->newLine();
            $this->warn('Unreadable billing values — reported, not rewritten:');
            foreach ($data['non_canonical'] as $value => $count) {
                $this->line("  {$value}: {$count}");
            }
        }

        $this->newLine();
        $this->line("Accounts with a billing value: {$data['assigned']}");
        $this->line("Accounts with none: {$data['unassigned']}");

        if ($comparison !== null) {
            $this->renderComparison($comparison);
        }

        return self::SUCCESS;
    }

    /**
     * The named list, read as plain text.
     *
     * One entry per line, blank lines and `#` comments skipped, in either the
     * key spelling or the address spelling — so the extension deny-list can be
     * pasted in exactly as it is written there.
     *
     * @return list<string>|null null when the file cannot be read
     */
    private function readList(string $path): ?array
    {
        if (! is_file($path) || ! is_readable($path)) {
            $this->error("Cannot read the comparison list: {$path}");

            return null;
        }

        $entries = [];
        foreach (preg_split('/\R/', (string) file_get_contents($path)) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            $entries[] = $line;
        }

        return $entries;
    }

    /**
     * @param  list<array{input:string,billing_account:?string,accounts:?int,state:string}>  $comparison
     */
    private function renderComparison(array $comparison): void
    {
        $this->newLine();
        $this->line('Named billing mailboxes');
        $this->table(
            ['Given', 'Billing', 'Accounts', 'State'],
            array_map(static fn (array $row): array => [
                $row['input'],
                $row['billing_account'] ?? '-',
                $row['accounts'] ?? '-',
                $row['state'],
            ], $comparison),
        );

        $this->newLine();
        /*
         * The wording is load-bearing. A count below the ceiling is evidence
         * for the owner to review, NOT a conclusion that the mailbox was
         * closed by hand — that is a separate domain concept and the backend
         * does not get to invent it from a number.
         */
        $this->comment('below-capacity means the mailbox holds fewer accounts than the ceiling. That is evidence to review, not a conclusion about why.');
    }
}
