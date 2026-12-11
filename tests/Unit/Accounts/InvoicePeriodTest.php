<?php

declare(strict_types=1);

namespace Tests\Unit\Accounts;

use App\Modules\Accounts\ValueObjects\InvoicePeriod;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The two halves of a billing month, from one configurable split day.
 *
 * LEVANT invoices its classifications twice a month. The boundary is a setting
 * — 15 today, possibly 10 later — and the whole reason this is a value object
 * rather than a literal scattered through the generator is that management
 * said the split WILL move.
 *
 * ## The property that matters more than the arithmetic
 *
 * A and B must TILE the month: together they cover every day exactly once, with
 * no gap and no overlap. A gap silently drops a day's money out of both
 * invoices; an overlap bills the same supplier payment twice. Neither is
 * recoverable once the files are sent, so the tiling is asserted directly on
 * every shape of month rather than inferred from the two ranges looking right.
 *
 * February is not an edge case here, it is the case: a split day of 15 is
 * ordinary, but `split + 1` must land on the 16th of a 28-day February and the
 * 16th of a 29-day one, and B's end must follow the month rather than a
 * constant.
 */
final class InvoicePeriodTest extends TestCase
{
    // ---- period A ------------------------------------------------------------

    public function test_period_a_runs_from_the_first_to_the_split_day(): void
    {
        $a = InvoicePeriod::a('2026-09', 15);

        $this->assertSame('2026-09-01', $a->start->toDateString());
        $this->assertSame('2026-09-15', $a->end->toDateString());
        $this->assertSame(InvoicePeriod::INDEX_A, $a->index);
        $this->assertSame(15, $a->splitDay);
        $this->assertSame('2026-09', $a->billingMonth);
    }

    public function test_period_a_follows_the_split_day_when_it_moves_to_ten(): void
    {
        $a = InvoicePeriod::a('2026-09', 10);

        $this->assertSame('2026-09-01', $a->start->toDateString());
        $this->assertSame('2026-09-10', $a->end->toDateString());
    }

    // ---- period B ------------------------------------------------------------

    public function test_period_b_starts_the_day_after_the_split_and_ends_the_month(): void
    {
        $b = InvoicePeriod::b('2026-09', 15);

        $this->assertSame('2026-09-16', $b->start->toDateString());
        $this->assertSame('2026-09-30', $b->end->toDateString());
        $this->assertSame(InvoicePeriod::INDEX_B, $b->index);
    }

    public function test_period_b_follows_the_split_day_when_it_moves_to_ten(): void
    {
        $b = InvoicePeriod::b('2026-09', 10);

        $this->assertSame('2026-09-11', $b->start->toDateString());
        $this->assertSame('2026-09-30', $b->end->toDateString());
    }

    // ---- every shape of month ------------------------------------------------

    /**
     * B's end is the month's own last day, never a constant.
     *
     * @return list<array{0:string,1:string}>
     */
    public static function monthEnds(): array
    {
        return [
            'january, 31 days' => ['2026-01', '2026-01-31'],
            'february, 28 days' => ['2026-02', '2026-02-28'],
            'leap february, 29 days' => ['2028-02', '2028-02-29'],
            'april, 30 days' => ['2026-04', '2026-04-30'],
            'december, 31 days' => ['2026-12', '2026-12-31'],
        ];
    }

    #[DataProvider('monthEnds')]
    public function test_period_b_ends_on_the_last_day_of_the_month(string $month, string $lastDay): void
    {
        $this->assertSame($lastDay, InvoicePeriod::b($month, 15)->end->toDateString());
    }

    /** The tiling property, asserted rather than assumed. */
    #[DataProvider('monthEnds')]
    public function test_the_two_periods_tile_the_month_with_no_gap_and_no_overlap(string $month, string $lastDay): void
    {
        foreach ([10, 15] as $split) {
            $a = InvoicePeriod::a($month, $split);
            $b = InvoicePeriod::b($month, $split);

            $this->assertSame($month.'-01', $a->start->toDateString(), "A must open the month at split {$split}");
            $this->assertSame($lastDay, $b->end->toDateString(), "B must close the month at split {$split}");

            // No gap and no overlap: B opens on exactly the day after A closes.
            $this->assertSame(
                $a->end->addDay()->toDateString(),
                $b->start->toDateString(),
                "a day fell between the periods, or they overlapped, at split {$split}",
            );
        }
    }

    // ---- membership ----------------------------------------------------------

    public function test_a_day_belongs_to_exactly_one_period(): void
    {
        $a = InvoicePeriod::a('2026-02', 15);
        $b = InvoicePeriod::b('2026-02', 15);

        // The boundary days, which is where an off-by-one would live.
        $this->assertTrue($a->covers('2026-02-15'));
        $this->assertFalse($b->covers('2026-02-15'));
        $this->assertTrue($b->covers('2026-02-16'));
        $this->assertFalse($a->covers('2026-02-16'));

        // The month's own edges.
        $this->assertTrue($a->covers('2026-02-01'));
        $this->assertTrue($b->covers('2026-02-28'));

        // A neighbouring month is not this period's business.
        $this->assertFalse($a->covers('2026-01-31'));
        $this->assertFalse($b->covers('2026-03-01'));
    }

    // ---- refusals ------------------------------------------------------------

    public function test_a_split_day_that_would_empty_a_period_is_refused(): void
    {
        // 0 leaves A with no days; 28 leaves B with none in February. A period
        // that cannot contain a day is a configuration error, not an invoice.
        $this->expectException(InvalidArgumentException::class);
        InvoicePeriod::a('2026-02', 0);
    }

    public function test_a_split_day_past_the_end_of_the_month_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        InvoicePeriod::b('2026-02', 28);
    }

    public function test_a_malformed_month_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        InvoicePeriod::a('2026-13', 15);
    }

    // ---- the split ceiling is the MONTH's length, not a constant -------------

    /**
     * The four cases that separate "28 is illegal" from "28 is illegal in a
     * 28-day month".
     *
     * The guard is `splitDay >= daysInMonth`, so the same number is legal in
     * January, illegal in an ordinary February, and legal again in a leap one.
     * Stating that as four explicit cases is what stops a future refactor from
     * replacing it with a constant 27 — which would pass every other test in
     * this file while quietly making a legal boundary unrepresentable, and, in
     * the other direction, a hardcoded 28 would let February's period B be
     * empty.
     *
     * @param  bool  $valid  whether this month/split pair is representable
     */
    #[DataProvider('splitCeilingCases')]
    public function test_the_split_ceiling_follows_the_month_length(string $month, int $splitDay, bool $valid): void
    {
        if (! $valid) {
            $this->expectException(InvalidArgumentException::class);
        }

        $a = InvoicePeriod::a($month, $splitDay);

        // Reached only in the valid cases: A ends on the split, and B still has
        // at least one day, which is the property the ceiling protects.
        $b = InvoicePeriod::b($month, $splitDay);
        $this->assertSame($splitDay, $a->end->day);
        $this->assertTrue($b->end->greaterThanOrEqualTo($b->start), 'period B was left empty');
    }

    /** @return array<string,array{0:string,1:int,2:bool}> */
    public static function splitCeilingCases(): array
    {
        return [
            '31-day january, split 28' => ['2026-01', 28, true],
            '28-day february, split 28' => ['2026-02', 28, false],
            'leap february, split 28' => ['2028-02', 28, true],
            'leap february, split 29' => ['2028-02', 29, false],
        ];
    }

    public function test_month_tiles_the_whole_billing_month(): void
    {
        $m = InvoicePeriod::month('2026-02');
        $this->assertSame(InvoicePeriod::INDEX_MONTH, $m->index);
        $this->assertSame('2026-02-01', $m->start->toDateString());
        $this->assertSame('2026-02-28', $m->end->toDateString());
        $this->assertTrue($m->covers('2026-02-01'));
        $this->assertTrue($m->covers('2026-02-28'));
        $this->assertFalse($m->covers('2026-03-01'));
        // Leap February runs to the 29th — the month's own last day, not a constant.
        $this->assertSame('2028-02-29', InvoicePeriod::month('2028-02')->end->toDateString());
    }
}
