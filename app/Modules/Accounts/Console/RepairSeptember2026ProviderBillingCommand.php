<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Console;

use App\Modules\Accounts\Models\ProviderBillingEntry;
use App\Modules\Accounts\ValueObjects\BillingDueDate;
use App\Modules\Accounts\ValueObjects\BillingPeriod;
use App\Platform\Audit\AuditLogger;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * The one-off repair of the September 2026 Provider Billing dataset.
 *
 * ## What went wrong
 *
 * These rows were captured before the billing-period work shipped, by an
 * extension that sent no payment history — so the resolver had nothing to read
 * and every row is `unresolved` with an empty شهر الفوترة and an empty
 * تاريخ الاستحقاق. Their legacy `due_date` came from the account's
 * `nextDueDate`: the invoice coming NEXT, which is the one invoice a payment
 * provably did not settle, and which frequently points into October.
 *
 * ## The one thing a person confirmed, and the one thing the data still decides
 *
 * The business confirmed the batch is September 2026. That is an external
 * statement — nothing in these rows could establish it — so the MONTH comes from
 * it and the scope is exactly it.
 *
 * The DAY is not taken on anybody's word. It comes from the snapshotted
 * `billing_day_of_month` where one exists, and otherwise from the day component
 * of the legacy date, which is the account's own billing day even when the month
 * around it is wrong. A row with neither is left alone and reported. Never the
 * 1st, never today's date.
 *
 * ## Honest about what it is
 *
 * The repaired rows record `september_2026_confirmed_repair`, not a resolver
 * reason. Labelling them as though the resolver had observed a previous
 * `Captured` and a failure block would put evidence in the audit trail that was
 * never captured — on rows whose whole problem is that the evidence is missing.
 *
 * ## What it will not touch
 *
 * Rows the resolver already answered (real evidence beats a statement about a
 * batch), rows outside September 2026, removed rows, and every invoice date,
 * amount, ACC, mailbox, payment timestamp and `recorded_at` on any row.
 */
final class RepairSeptember2026ProviderBillingCommand extends Command
{
    /** The batch this repair is authorised for, and nothing else. */
    private const MONTH = '2026-09';

    private const REASON = 'september_2026_confirmed_repair';

    protected $signature = 'provider-billing:repair-september-2026
        {--apply : write the repairs. Without it nothing is changed}';

    protected $description = 'Plan (and optionally apply) the confirmed September 2026 Provider Billing repair';

    public function handle(AuditLogger $audit): int
    {
        $apply = (bool) $this->option('apply');

        /*
         * Every live row in the batch, resolved or not.
         *
         * The already-resolved ones are counted and reported rather than
         * filtered out of the query, because "116 candidates, 4 already
         * resolved" is what tells an operator the scope is the one they meant.
         */
        $candidates = ProviderBillingEntry::query()
            ->current()
            ->where('billing_month', self::MONTH)
            ->orderBy('id')
            ->get();

        $plan = [];
        $alreadyResolved = 0;
        $fromSnapshot = 0;
        $fromLegacyDay = 0;
        $unrepairable = [];

        foreach ($candidates as $entry) {
            if ($entry->billing_period_month !== null) {
                // Real evidence beats a statement about a batch.
                $alreadyResolved++;

                continue;
            }

            $day = BillingDueDate::day($entry->billing_day_of_month);
            $source = 'snapshot';

            if ($day === null) {
                /*
                 * The month in the legacy date is known wrong; the DAY in it is
                 * the account's own billing day.
                 *
                 * `due_date` is NOT NULL on this table, so the null-safe read is
                 * only insurance against a future migration — a missing date
                 * falls into the same single unrepairable path as a day outside
                 * 1-28 rather than needing a branch of its own.
                 */
                $day = BillingDueDate::day((int) ($entry->due_date?->format('j') ?? 0));
                $source = 'legacy-day';
            }

            $dueDate = $day === null ? null : BillingDueDate::compose(self::MONTH, $day);

            if ($dueDate === null) {
                /*
                 * Left alone, not clamped. A day outside 1-28 means the
                 * evidence is wrong, and repairing it into the 28th would turn
                 * a broken row into a confident one.
                 */
                $unrepairable[] = [
                    'entry' => $entry->public_id,
                    'acc' => $entry->acc_snapshot,
                    // Starlink never issues a day past the 28th, so a value
                    // outside it means the evidence is wrong.
                    'reason' => 'day '.($entry->due_date?->format('j') ?? '?').' is outside 1-28',
                ];

                continue;
            }

            $source === 'snapshot' ? $fromSnapshot++ : $fromLegacyDay++;

            $plan[] = [
                'entry' => $entry,
                'due_date' => $dueDate->toDateString(),
                'day' => $day,
                'source' => $source,
                'legacy_was_october' => $entry->due_date !== null
                    && $entry->due_date->format('Y-m') !== self::MONTH,
            ];
        }

        $october = count(array_filter($plan, static fn (array $p): bool => $p['legacy_was_october']));

        $this->line('Candidate rows: '.$candidates->count());
        $this->line('  Already resolved (untouched): '.$alreadyResolved);
        $this->line('  Missing billing period: '.(count($plan) + count($unrepairable)));
        $this->line('  October legacy due dates: '.$october);
        $this->line('  Using snapshotted billing day: '.$fromSnapshot);
        $this->line('  Using legacy due-date day only: '.$fromLegacyDay);
        $this->line('  Cannot safely repair: '.count($unrepairable));

        foreach ($unrepairable as $row) {
            // Enough identity to audit the questionable rows, and nothing more:
            // the public id and the ACC, never the amount or the mailbox.
            $this->warn("  - {$row['entry']} ({$row['acc']}): {$row['reason']}");
        }

        if (! $apply) {
            $this->newLine();
            $this->info('Dry run. Nothing was changed. Re-run with --apply to write these repairs.');

            return self::SUCCESS;
        }

        if ($plan === []) {
            $this->info('Nothing to repair.');

            return self::SUCCESS;
        }

        DB::transaction(function () use ($plan): void {
            foreach ($plan as $row) {
                /** @var ProviderBillingEntry $entry */
                $entry = $row['entry'];

                $fields = [
                    'billing_period_month' => self::MONTH,
                    'billing_period_state' => BillingPeriod::RESOLVED,
                    'billing_period_reason' => self::REASON,
                    'billing_due_date' => $row['due_date'],
                ];

                /*
                 * The snapshot is filled in only where it was missing — where
                 * it existed it was the SOURCE of the day above, and rewriting
                 * it would be circular.
                 */
                if ($entry->billing_day_of_month === null) {
                    $fields['billing_day_of_month'] = $row['day'];
                }

                /*
                 * The legacy scalar is corrected too, so nothing anywhere still
                 * says October. It stays out of the operational surfaces either
                 * way; this is so an operator reading the row in the database
                 * does not find a contradiction.
                 */
                if ($row['legacy_was_october']) {
                    $fields['due_date'] = $row['due_date'];
                }

                $entry->forceFill($fields)->save();
            }
        });

        $audit->success('accounts', 'provider_billing.september_2026_repaired', null, [
            'billing_month' => self::MONTH,
            'repaired' => count($plan),
            'from_snapshot' => $fromSnapshot,
            'from_legacy_day' => $fromLegacyDay,
            'left_unrepaired' => count($unrepairable),
        ]);

        $this->newLine();
        $this->info('Repaired '.count($plan).' row(s). '.count($unrepairable).' left untouched.');

        return self::SUCCESS;
    }
}
