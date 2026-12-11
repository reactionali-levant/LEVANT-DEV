<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\Billing;

use App\Modules\Accounts\Models\BillingAccountReservation;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\ValueObjects\BillingAccountKey;

/**
 * A read-only census of what the billing column actually holds.
 *
 * This runs before the allocator is ever switched on, and answers the two
 * questions the rollout depends on:
 *
 *  - **Is the data good enough to allocate from?** Production `billing_account`
 *    is not yet synchronised from the owner's workbook, so today's counts are
 *    counts of what we happen to know. `unassigned` is the size of that gap.
 *  - **Was `BLOCKED_BILLING_EMAILS` ever a capacity list?** If every one of the
 *    extension's 29 hand-maintained entries counts 75 or more, capacity
 *    replaces the list outright. If one counts fewer, "manually closed" is a
 *    separate domain concept and gets designed on that evidence rather than
 *    guessed at now.
 *
 * **Nothing here writes.** Not a settled reservation, not a normalised value,
 * not a timestamp. Lapsed reservations are excluded by predicate rather than by
 * being expired, and text the grammar cannot read is reported rather than
 * repaired — the unreadable values ARE the finding, and a census that tidied
 * them away would delete its own evidence.
 */
final readonly class BillingCapacityReport
{
    public const STATE_FULL = 'FULL';

    public const STATE_AVAILABLE = 'AVAILABLE';

    /** Persisted rows alone already exceed the ceiling. Legacy data, never produced by the allocator. */
    public const STATE_OVER_CAPACITY = 'OVER_CAPACITY';

    /** `compare()` only: the named mailbox is at or past the ceiling. */
    public const STATE_CAPACITY_FULL = 'capacity-full';

    /**
     * `compare()` only: the named mailbox holds fewer than the ceiling.
     *
     * A statement about a count, and nothing else. It is NOT "manually
     * closed" — see the docblock on `compare()`.
     */
    public const STATE_BELOW_CAPACITY = 'below-capacity';

    /** `compare()` only: the list named something the grammar cannot read. */
    public const STATE_UNREADABLE = 'unreadable';

    public function __construct(private BillingAccountAllocator $allocator) {}

    /**
     * @param  int|null  $day  one billing-day family, or every family
     * @return array{
     *     capacity:int,
     *     day:int|null,
     *     families:array<int,array<string,array{accounts:int,reservations:int,effective:int,state:string}>>,
     *     over_capacity:array<string,int>,
     *     non_canonical:array<string,int>,
     *     assigned:int,
     *     unassigned:int,
     * }
     */
    public function build(?int $day = null): array
    {
        $capacity = $this->allocator->capacity();

        $families = [];
        $nonCanonical = [];
        $assigned = 0;
        $unassigned = 0;

        /*
         * One grouped scan of distinct stored values, plus one over holding
         * reservations. The estate has thousands of rows and dozens of distinct
         * billing values, so this collapses in the engine and the day filter is
         * applied to the parsed result rather than as a second query.
         */
        foreach ($this->storedCounts() as $stored => $count) {
            if (trim((string) $stored) === '') {
                $unassigned += $count;

                continue;
            }

            $assigned += $count;
            $key = BillingAccountKey::tryParse((string) $stored);

            if ($key === null) {
                $nonCanonical[(string) $stored] = ($nonCanonical[(string) $stored] ?? 0) + $count;

                continue;
            }
            if ($day !== null && $key->day !== $day) {
                continue;
            }

            $families[$key->day][$key->value]['accounts']
                = ($families[$key->day][$key->value]['accounts'] ?? 0) + $count;
        }

        foreach ($this->reservationCounts() as $stored => $count) {
            $key = BillingAccountKey::tryParse((string) $stored);
            if ($key === null || ($day !== null && $key->day !== $day)) {
                continue;
            }

            $families[$key->day][$key->value]['reservations']
                = ($families[$key->day][$key->value]['reservations'] ?? 0) + $count;
        }

        $overCapacity = [];
        foreach ($families as $familyDay => $mailboxes) {
            ksort($mailboxes);
            foreach ($mailboxes as $mailbox => $counts) {
                $accounts = $counts['accounts'] ?? 0;
                $reservations = $counts['reservations'] ?? 0;
                $effective = $accounts + $reservations;

                if ($accounts > $capacity) {
                    $state = self::STATE_OVER_CAPACITY;
                    $overCapacity[$mailbox] = $accounts;
                } elseif ($effective >= $capacity) {
                    $state = self::STATE_FULL;
                } else {
                    $state = self::STATE_AVAILABLE;
                }

                $mailboxes[$mailbox] = [
                    'accounts' => $accounts,
                    'reservations' => $reservations,
                    'effective' => $effective,
                    'state' => $state,
                ];
            }
            $families[$familyDay] = $mailboxes;
        }
        ksort($families);

        return [
            'capacity' => $capacity,
            'day' => $day,
            'families' => $families,
            'over_capacity' => $overCapacity,
            'non_canonical' => $nonCanonical,
            'assigned' => $assigned,
            'unassigned' => $unassigned,
        ];
    }

    /**
     * What a named list of billing mailboxes actually holds.
     *
     * Built for one question: what was `BLOCKED_BILLING_EMAILS` ever saying?
     * The extension has been choosing mailboxes against a 29-entry deny-list
     * somebody maintains by hand, and until the column is backfilled nobody can
     * tell whether those entries meant "full" or something else. The list is
     * INPUT — the values are not hard-coded here, because they belong to the
     * extension and the backend is answering a question about them, not
     * owning them.
     *
     * The classification stops at the count. `below-capacity` says a mailbox
     * holds fewer than the ceiling and nothing more; it deliberately does NOT
     * say "manually closed", because that is a second domain concept and
     * inventing it from a number would be the backend deciding a product
     * question on the owner behalf. It is evidence for review.
     *
     * @param  list<string>  $inputs  key or address spelling, in the order given
     * @return list<array{input:string,billing_account:?string,accounts:?int,state:string}>
     */
    public function compare(array $inputs): array
    {
        $occupancy = [];
        foreach ($this->storedCounts() as $stored => $count) {
            $key = BillingAccountKey::tryParse((string) $stored);
            if ($key !== null) {
                // Folded, so the historic `bg-2` spelling counts toward the
                // same mailbox the list names as `bg-2@…` or `bg.2`.
                $occupancy[$key->value] = ($occupancy[$key->value] ?? 0) + $count;
            }
        }

        $capacity = $this->allocator->capacity();
        $out = [];

        foreach ($inputs as $input) {
            $key = BillingAccountKey::tryParseMailbox($input);
            if ($key === null) {
                $out[] = [
                    'input' => $input,
                    'billing_account' => null,
                    'accounts' => null,
                    'state' => self::STATE_UNREADABLE,
                ];

                continue;
            }

            // A mailbox nobody uses reports zero rather than being dropped:
            // "blocked in the extension, empty in the estate" is the most
            // interesting row in the list, and omitting it would hide it.
            $count = $occupancy[$key->value] ?? 0;

            $out[] = [
                'input' => $input,
                'billing_account' => $key->value,
                'accounts' => $count,
                'state' => $count >= $capacity ? self::STATE_CAPACITY_FULL : self::STATE_BELOW_CAPACITY,
            ];
        }

        return $out;
    }

    /**
     * Distinct stored values and how many accounts carry each.
     *
     * NULL and blank collapse to one bucket keyed by the empty string — both
     * mean "no mailbox", and the report only ever adds them together.
     *
     * @return array<string,int>
     */
    private function storedCounts(): array
    {
        $out = [];

        StarlinkAccount::query()
            ->selectRaw('billing_account, COUNT(*) as aggregate')
            ->groupBy('billing_account')
            ->get()
            ->each(function ($row) use (&$out): void {
                $key = (string) ($row->billing_account ?? '');
                $out[$key] = ($out[$key] ?? 0) + (int) $row->aggregate;
            });

        return $out;
    }

    /** @return array<string,int> */
    private function reservationCounts(): array
    {
        return BillingAccountReservation::query()
            ->holding()
            ->selectRaw('billing_account, COUNT(*) as aggregate')
            ->groupBy('billing_account')
            ->pluck('aggregate', 'billing_account')
            ->map(static fn ($count): int => (int) $count)
            ->all();
    }
}
