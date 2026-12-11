<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\ProviderBilling;

use App\Modules\Accounts\Models\ProviderBillingEntry;
use App\Modules\Accounts\ValueObjects\MoneyCents;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * The supplier's reconciliation arithmetic, done on the server.
 *
 * "$115 × 100 = $11,500, $120 × 12 = $1,440" — the shape a person checks an
 * invoice with. Nobody types the counts: every amount was already captured one
 * account at a time, so the breakdown is a `GROUP BY` over what is there, and
 * it adapts on its own when next month's package prices differ.
 *
 * ## Effective entries only
 *
 * `current()` — `superseded_at IS NULL`. A $115 entry corrected to $110 must
 * count once, as $110; the superseded original is not a payment that happened.
 * A deliberate SECOND entry is a different thing entirely and stays counted,
 * which is why the filter is the supersession marker and not "one row per ACC".
 *
 * ## Counting is SQL, adding is PHP
 *
 * `COUNT(*)` is exact on every driver. `SUM(amount_usd)` is not: MySQL returns
 * DECIMAL and SQLite has no DECIMAL type, so the aggregate a test asserts would
 * not be the aggregate production computes. Subtotals are therefore integer
 * cents multiplied in PHP — see `MoneyCents`.
 */
final readonly class ProviderBillingDailyBreakdown
{
    /**
     * One day's money, grouped two ways.
     *
     * @param  Builder<ProviderBillingEntry>  $scope  already narrowed to what the caller may see
     * @return array{
     *     date:string,
     *     entry_count:int,
     *     distinct_amount_count:int,
     *     grand_total_usd:string,
     *     amounts:list<array{amount_usd:string,count:int,subtotal_usd:string,is_rare:bool}>,
     *     billing_accounts:list<array{billing_account:string,entry_count:int,subtotal_usd:string,amounts:list<array{amount_usd:string,count:int,subtotal_usd:string}>}>
     * }
     */
    public function forDate(Builder $scope, CarbonImmutable $date): array
    {
        /*
         * The day the SUPPLIER PAID.
         *
         * The two time dimensions here are deliberately different and it is
         * worth being explicit, because coupling them is what produced every
         * date bug this feature has had:
         *
         *   MONTH — `billing_month`, the month the supplier PAID. `Y-m` of the
         *           day below, always.
         *   DAY   — `paid_on`, the day the provider took the money. The
         *           supplier sends LEVANT one invoice per day listing what they
         *           actually paid that day, so this is the reconciliation unit.
         *
         * It is NOT the invoice due date. An April invoice settled on 9
         * September is on the 9 September supplier invoice; grouping by the
         * invoice would leave that day's total unmatchable against the paper.
         * It is NOT `recorded_at` either — a payment typed in the next morning
         * did not move to the next day.
         *
         * `paid_on` was added by the 2026-09-08 refile migration for exactly
         * this, with its own index, and the breakdown was left on `due_date`.
         * The fixture set both columns to the same value, so nothing could tell.
         */
        $rows = (clone $scope)
            ->current()
            ->whereDate('paid_on', $date->toDateString())
            ->get(['amount_usd', 'billing_account']);

        $byAmount = [];
        $byMailbox = [];
        $entryCount = 0;
        $grandCents = 0;

        foreach ($rows as $row) {
            $stored = (string) $row->amount_usd;
            $cents = MoneyCents::fromDecimalString($stored);

            // Keyed by the CENTS, not by the stored string: `115` and `115.00`
            // are one amount, and two drivers may hand back either spelling.
            $byAmount[$cents] = ($byAmount[$cents] ?? 0) + 1;

            $mailbox = (string) $row->billing_account;
            $byMailbox[$mailbox][$cents] = ($byMailbox[$mailbox][$cents] ?? 0) + 1;

            $entryCount++;
            $grandCents += $cents;
        }

        return [
            'date' => $date->toDateString(),
            'entry_count' => $entryCount,
            'distinct_amount_count' => count($byAmount),
            'grand_total_usd' => MoneyCents::toDecimalString($grandCents),
            'amounts' => $this->amountRows($byAmount, $entryCount),
            'billing_accounts' => $this->mailboxRows($byMailbox),
        ];
    }

    /**
     * Every date in a month that carries money, with its total.
     *
     * The workspace's day list. One query rather than one per candidate day,
     * because a month has thirty-one of those and thirty of them are usually
     * empty.
     *
     * @param  Builder<ProviderBillingEntry>  $scope
     * @return list<array{date:string,entry_count:int,total_usd:string}>
     */
    public function daysInMonth(Builder $scope, string $month): array
    {
        $rows = (clone $scope)
            ->current()
            ->where('billing_month', $month)
            // The same dimension as `forDate()`, which is not optional: a list
            // that offers a date whose detail comes back empty — or omits one
            // that has money — is a reconciliation nobody can check.
            ->get(['paid_on', 'amount_usd']);

        $days = [];
        foreach ($rows as $row) {
            $date = $row->paid_on?->toDateString() ?? '';
            if ($date === '') {
                continue;
            }
            $days[$date]['count'] = ($days[$date]['count'] ?? 0) + 1;
            $days[$date]['cents'] = ($days[$date]['cents'] ?? 0)
                + MoneyCents::fromDecimalString((string) $row->amount_usd);
        }

        ksort($days);

        return array_values(array_map(
            static fn (array $d, string $date): array => [
                'date' => $date,
                'entry_count' => $d['count'],
                'total_usd' => MoneyCents::toDecimalString($d['cents']),
            ],
            $days,
            array_keys($days),
        ));
    }

    /**
     * @param  array<int,int>  $byAmount  cents => count
     * @return list<array{amount_usd:string,count:int,subtotal_usd:string,is_rare:bool}>
     */
    private function amountRows(array $byAmount, int $entryCount): array
    {
        // Commonest first — the supplier is checking the bulk price before the
        // exceptions, and the exceptions are what the rare hint is for.
        arsort($byAmount);

        $minSample = (int) config('accounts.provider_billing.breakdown.rare_min_sample', 10);
        $maxCount = (int) config('accounts.provider_billing.breakdown.rare_max_count', 2);

        $out = [];
        foreach ($byAmount as $cents => $count) {
            $out[] = [
                'amount_usd' => MoneyCents::toDecimalString($cents),
                'count' => $count,
                'subtotal_usd' => MoneyCents::toDecimalString($cents * $count),
                /*
                 * A REVIEW HINT and nothing else. Never a rejection, never a
                 * validity flag — rare packages and legitimate special cases
                 * exist, and the ledger's job is to record what was paid.
                 *
                 * Withheld below `rare_min_sample`, because on a day with four
                 * entries there is no common amount for anything to be rare
                 * against and every row would carry the badge.
                 */
                'is_rare' => $entryCount >= $minSample && $count <= $maxCount,
            ];
        }

        return $out;
    }

    /**
     * @param  array<string,array<int,int>>  $byMailbox
     * @return list<array{billing_account:string,entry_count:int,subtotal_usd:string,amounts:list<array{amount_usd:string,count:int,subtotal_usd:string}>}>
     */
    private function mailboxRows(array $byMailbox): array
    {
        ksort($byMailbox);

        $out = [];
        foreach ($byMailbox as $mailbox => $amounts) {
            arsort($amounts);

            $rows = [];
            $mailboxCents = 0;
            $mailboxCount = 0;
            foreach ($amounts as $cents => $count) {
                $rows[] = [
                    'amount_usd' => MoneyCents::toDecimalString($cents),
                    'count' => $count,
                    'subtotal_usd' => MoneyCents::toDecimalString($cents * $count),
                ];
                $mailboxCents += $cents * $count;
                $mailboxCount += $count;
            }

            $out[] = [
                /*
                 * The SNAPSHOT the entry was captured under, because that is
                 * the column this groups by.
                 *
                 * Grouping by the account's mailbox TODAY would rewrite last
                 * month's breakdown every time the allocator moves an account,
                 * and a reconciliation that changes after the fact reconciles
                 * nothing.
                 */
                'billing_account' => $mailbox,
                'entry_count' => $mailboxCount,
                'subtotal_usd' => MoneyCents::toDecimalString($mailboxCents),
                'amounts' => $rows,
            ];
        }

        return $out;
    }
}
