<?php

declare(strict_types=1);

namespace Tests\Unit\Accounts;

use App\Modules\Accounts\ValueObjects\BillingDueDate;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * تاريخ الاستحقاق — the day this cycle was due.
 *
 * Two inputs, both snapshotted on the row: the cycle
 * (`billing_period_month`, read from the payment attempts) and the account's own
 * `billingDayOfMonth` as the provider stated it for the SELECTED ACC.
 *
 * It is computed ONCE, at registration, and stored. Composing it at display or
 * export time from the wall-clock month would make a historical row mean
 * something different every month it is opened, which is the defect the legacy
 * `due_date` column already has.
 */
final class BillingDueDateTest extends TestCase
{
    // ---- C10-C11. the ordinary case -----------------------------------------

    public function test_it_joins_the_cycle_month_to_the_accounts_billing_day(): void
    {
        $this->assertSame('2026-09-07', BillingDueDate::compose('2026-09', 7)?->toDateString());
        $this->assertSame('2026-08-11', BillingDueDate::compose('2026-08', 11)?->toDateString());
        $this->assertSame('2026-01-01', BillingDueDate::compose('2026-01', 1)?->toDateString());
    }

    /**
     * Starlink never issues a billing day past the 28th.
     *
     * A confirmed provider invariant, and it removes a whole class of
     * arithmetic: every valid day exists in every month, so the composition is
     * an exact join and there is no short-February case to resolve.
     *
     * This replaces a month-end CLAMP — `2026-09` + 31 used to produce
     * `2026-09-30`. That was defensible while 31 looked like a value the
     * provider could send; now that it cannot, clamping would be silently
     * repairing evidence that is wrong, and turning a broken provider document
     * into a confident due date is the failure this whole feature exists to
     * avoid.
     */
    #[DataProvider('daysStarlinkNeverIssues')]
    public function test_a_day_past_the_28th_is_refused_rather_than_repaired(int $day): void
    {
        $this->assertNull(
            BillingDueDate::compose('2026-09', $day),
            "day {$day} was repaired into a date instead of being refused",
        );
        $this->assertNull(BillingDueDate::day($day));
    }

    /** @return array<string,array{0:int}> */
    public static function daysStarlinkNeverIssues(): array
    {
        return [
            '29th' => [29],
            '30th' => [30],
            '31st' => [31],
        ];
    }

    /**
     * The 28th is valid in every month, February included.
     *
     * The control for the rule above: a boundary test that only proves refusal
     * would pass just as well if the whole thing refused everything.
     */
    public function test_the_28th_composes_in_every_month(): void
    {
        $this->assertSame('2026-02-28', BillingDueDate::compose('2026-02', 28)?->toDateString());
        $this->assertSame('2026-09-28', BillingDueDate::compose('2026-09', 28)?->toDateString());
        $this->assertSame('2028-02-28', BillingDueDate::compose('2028-02', 28)?->toDateString());
    }

    /** And an ordinary day in a short month is an exact join, not a clamp. */
    public function test_a_short_month_needs_no_arithmetic(): void
    {
        $this->assertSame('2026-02-07', BillingDueDate::compose('2026-02', 7)?->toDateString());
    }

    // ---- C12. it never reads the clock --------------------------------------

    /**
     * The same two inputs always produce the same date.
     *
     * Stated as a test because the alternative — composing the day with
     * "this month" at render time — is the obvious shortcut and is wrong in a
     * way nobody notices until a historical export is opened in a later month.
     */
    public function test_the_answer_does_not_depend_on_when_it_is_asked(): void
    {
        $this->assertSame('2024-03-07', BillingDueDate::compose('2024-03', 7)?->toDateString());
        $this->assertSame('2031-12-07', BillingDueDate::compose('2031-12', 7)?->toDateString());
    }

    // ---- C13. fail closed ----------------------------------------------------

    /** @return array<string,array{0:mixed}> */
    public static function unusableDays(): array
    {
        return [
            'zero' => [0],
            'negative' => [-1],
            'past the provider maximum' => [29],
            'past the longest month' => [32],
            'absurd' => [999],
            'null' => [null],
            'text' => ['seventh'],
            'empty' => [''],
            'fractional' => [7.5],
        ];
    }

    /**
     * No billing day, no due date — never a guess.
     *
     * The 1st is the tempting default and it would be wrong on every account
     * whose cycle starts anywhere else, while looking exactly like a real date
     * in a column managers reconcile against.
     */
    #[DataProvider('unusableDays')]
    public function test_an_unusable_billing_day_produces_no_date(mixed $day): void
    {
        $this->assertNull(BillingDueDate::compose('2026-09', $day));
    }

    /** @return array<string,array{0:string}> */
    public static function unusableMonths(): array
    {
        return [
            'empty' => [''],
            'a full date' => ['2026-09-07'],
            'month 13' => ['2026-13'],
            'month 00' => ['2026-00'],
            'two digits' => ['26-09'],
            'text' => ['September'],
        ];
    }

    #[DataProvider('unusableMonths')]
    public function test_an_unusable_cycle_month_produces_no_date(string $month): void
    {
        $this->assertNull(BillingDueDate::compose($month, 7));
    }

    // ---- the day itself ------------------------------------------------------

    /**
     * @return array<string,array{0:mixed,1:?int}>
     *
     * The provider sends the day as a JSON number; a client may serialise it as
     * a string. Both are the same day, and anything else is not a day.
     */
    public static function dayCandidates(): array
    {
        return [
            'integer' => [7, 7],
            'numeric string' => ['7', 7],
            'padded string' => ['07', 7],
            'last valid' => [28, 28],
            'one past the provider maximum' => [29, null],
            'first valid' => [1, 1],
            'zero' => [0, null],
            'past 31' => [32, null],
            'a real calendar day Starlink never bills on' => [31, null],
            'float' => [7.5, null],
            'text' => ['x', null],
            'null' => [null, null],
        ];
    }

    #[DataProvider('dayCandidates')]
    public function test_the_billing_day_is_read_strictly(mixed $raw, ?int $expected): void
    {
        $this->assertSame($expected, BillingDueDate::day($raw));
    }
}
