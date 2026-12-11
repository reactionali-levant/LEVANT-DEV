<?php

declare(strict_types=1);

namespace App\Modules\Accounts\ValueObjects;

use Carbon\CarbonImmutable;
use InvalidArgumentException;
use Throwable;

/**
 * One half of a billing month — the unit LEVANT invoices its classifications by.
 *
 * ## Why a value object and not two dates on a query
 *
 * The boundary is configuration. It is 15 today and management has said it may
 * become 10, so the arithmetic exists once, here, and every surface that needs
 * "which days are period A of October" asks this rather than re-deriving it.
 * The generator, the diff and the UI labels all read the same answer, which is
 * the only way the label on a button can be trusted to describe the rows behind
 * it.
 *
 * ## The invariant this class exists to hold
 *
 * A and B TILE the month: every day is in exactly one of them. A gap drops a
 * day's supplier payments out of both invoices; an overlap bills the same
 * payment to a classification twice. Both are unrecoverable once the files are
 * sent, so B's start is DERIVED from A's end (`splitDay + 1`) rather than
 * computed independently, and B's end is the month's own last day rather than a
 * constant — 28, 29, 30 and 31 are all ordinary here.
 *
 * ## Deliberately NOT named BillingPeriod or ProviderBillingPeriod
 *
 * Both names are taken in this namespace and mean different things:
 * `ProviderBillingPeriod` is which DAY and MONTH a supplier payment is filed
 * under, and `BillingPeriod` is which provider CYCLE that payment settles.
 * This is a third, unrelated concept — the half-month LEVANT bills for — and
 * reusing either name would put three meanings on one word in a financial
 * module that already has scar tissue from exactly that.
 */
final readonly class InvoicePeriod
{
    public const INDEX_A = 'a';

    public const INDEX_B = 'b';

    /**
     * The whole billing month, day 1 through its own last day.
     *
     * The simplified month-end export (owner 2026-11-06) invoices the entire
     * current month in one go, with no A/B split. The two halves above stay for
     * the historical batches that were issued under the split; a given month is
     * ever issued one way, so a whole-month batch never overlaps an A/B one.
     */
    public const INDEX_MONTH = 'm';

    private function __construct(
        /** `Y-m`, the month being invoiced. */
        public string $billingMonth,
        /** `a` or `b`. Half the canonical identity of a batch; the dates are evidence. */
        public string $index,
        public CarbonImmutable $start,
        public CarbonImmutable $end,
        /** The split this period was built from, carried so a batch can record it. */
        public int $splitDay,
    ) {}

    /** Day 1 through the split day, inclusive. */
    public static function a(string $billingMonth, int $splitDay): self
    {
        $first = self::firstDayOf($billingMonth);
        self::guardSplitDay($first, $splitDay);

        return new self(
            $billingMonth,
            self::INDEX_A,
            $first,
            $first->setDay($splitDay),
            $splitDay,
        );
    }

    /** The day after the split through the month's own last day, inclusive. */
    public static function b(string $billingMonth, int $splitDay): self
    {
        $first = self::firstDayOf($billingMonth);
        self::guardSplitDay($first, $splitDay);

        return new self(
            $billingMonth,
            self::INDEX_B,
            $first->setDay($splitDay + 1),
            $first->endOfMonth()->startOfDay(),
            $splitDay,
        );
    }

    /** Both halves of the month, in order. Callers that need the pair say so. */
    /** @return array{0:self,1:self} */
    public static function bothFor(string $billingMonth, int $splitDay): array
    {
        return [self::a($billingMonth, $splitDay), self::b($billingMonth, $splitDay)];
    }

    /**
     * The whole month as one period — the current month-end export's unit.
     *
     * No split applies, so there is no split day to guard; `splitDay` is set to
     * the month's own length purely so the recorded value stays a real day of
     * the month and can never be mistaken for an A/B boundary (a boundary must
     * be `< daysInMonth`).
     */
    public static function month(string $billingMonth): self
    {
        $first = self::firstDayOf($billingMonth);

        return new self(
            $billingMonth,
            self::INDEX_MONTH,
            $first,
            $first->endOfMonth()->startOfDay(),
            $first->daysInMonth,
        );
    }

    /** Whether a calendar day falls inside this period. */
    public function covers(string $day): bool
    {
        try {
            $date = CarbonImmutable::createFromFormat('Y-m-d', $day)->startOfDay();
        } catch (Throwable) {
            return false;
        }

        return $date->greaterThanOrEqualTo($this->start) && $date->lessThanOrEqualTo($this->end);
    }

    private static function firstDayOf(string $billingMonth): CarbonImmutable
    {
        if (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $billingMonth) !== 1) {
            throw new InvalidArgumentException('invalid_billing_month');
        }

        return CarbonImmutable::createFromFormat('Y-m-d', $billingMonth.'-01')->startOfDay();
    }

    /**
     * A split that would leave either half empty is a configuration error.
     *
     * Bounded against THIS month's length, not against 31: a split of 28 tiles
     * January correctly and leaves February's period B with no days at all, and
     * an invoice period that cannot contain a day is not an invoice.
     */
    private static function guardSplitDay(CarbonImmutable $first, int $splitDay): void
    {
        if ($splitDay < 1 || $splitDay >= $first->daysInMonth) {
            throw new InvalidArgumentException('invalid_invoice_split_day');
        }
    }
}
