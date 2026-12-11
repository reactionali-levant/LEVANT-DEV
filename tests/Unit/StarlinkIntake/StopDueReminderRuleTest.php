<?php

declare(strict_types=1);

namespace Tests\Unit\StarlinkIntake;

use App\Modules\StarlinkIntake\Services\StopDueReminder\StopDueReminderRule as Rule;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The near-due window, the calendar it is counted on, and the interval —
 * the rule alone, with the account's stored value handed in raw.
 */
final class StopDueReminderRuleTest extends TestCase
{
    /** @return iterable<string,array{string,string,?int}> */
    public static function window(): iterable
    {
        yield 'due today' => ['2026-10-18', Rule::QUALIFIES, 0];
        yield 'due tomorrow' => ['2026-10-19', Rule::QUALIFIES, 1];
        yield 'due in two days' => ['2026-10-20', Rule::QUALIFIES, 2];
        yield 'due in three days' => ['2026-10-21', Rule::QUALIFIES, 3];
        yield 'due in four days' => ['2026-10-22', Rule::DUE_DATE_FAR, 4];
        yield 'due yesterday' => ['2026-10-17', Rule::DUE_DATE_PASSED, -1];
        yield 'due last month' => ['2026-09-20', Rule::DUE_DATE_PASSED, -28];
    }

    #[DataProvider('window')]
    public function test_the_window_is_zero_to_three_days_inclusive(string $due, string $decision, int $days): void
    {
        $this->assertSame(
            ['decision' => $decision, 'payment_due_date' => $due, 'days_until_due' => $days],
            Rule::decide('2026-10-18', $due),
        );
    }

    public function test_the_window_crosses_a_month_and_a_year_by_calendar_days(): void
    {
        $this->assertSame(Rule::QUALIFIES, Rule::decide('2026-10-30', '2026-11-02')['decision']);
        $this->assertSame(3, Rule::decide('2026-12-30', '2027-01-02')['days_until_due']);
        $this->assertSame(Rule::DUE_DATE_FAR, Rule::decide('2026-12-29', '2027-01-02')['decision']);
        // 2028 is a leap year: 28 Feb → 2 Mar is three days, not two.
        $this->assertSame(3, Rule::decide('2028-02-28', '2028-03-02')['days_until_due']);
    }

    /** As stored: MySQL hands back `Y-m-d`, a date cast writes midnight, a model hands a date object. */
    public function test_a_stored_date_is_read_in_each_shape_it_is_stored_in(): void
    {
        $this->assertSame(2, Rule::decide('2026-10-18', '2026-10-20')['days_until_due']);
        $this->assertSame(2, Rule::decide('2026-10-18', '2026-10-20 00:00:00')['days_until_due']);
        $this->assertSame(2, Rule::decide('2026-10-18', CarbonImmutable::parse('2026-10-20', 'Asia/Damascus'))['days_until_due']);
    }

    public function test_a_missing_due_date_is_missing(): void
    {
        $this->assertSame(Rule::DUE_DATE_MISSING, Rule::decide('2026-10-18', null)['decision']);
        $this->assertSame(Rule::DUE_DATE_MISSING, Rule::decide('2026-10-18', '')['decision']);
    }

    /** @return iterable<string,array{mixed}> */
    public static function unreadable(): iterable
    {
        yield 'text' => ['قريباً'];
        yield 'a billing day' => ['20'];
        yield 'day first' => ['20/10/2026'];
        yield 'not a date' => ['2026-02-30'];
        yield 'zero date' => ['0000-00-00'];
        yield 'a number' => [20];
    }

    #[DataProvider('unreadable')]
    public function test_an_unreadable_due_date_is_never_guessed(mixed $stored): void
    {
        $this->assertSame(
            ['decision' => Rule::DUE_DATE_UNREADABLE, 'payment_due_date' => null, 'days_until_due' => null],
            Rule::decide('2026-10-18', $stored),
        );
    }

    /** The application's calendar decides the day, not UTC's. */
    public function test_the_business_day_is_the_application_calendar(): void
    {
        config()->set('app.timezone', 'Asia/Damascus');
        $lateUtc = CarbonImmutable::parse('2026-10-17 22:30:00', 'UTC');

        $this->assertSame('2026-10-18', Rule::businessDay($lateUtc));
        $this->assertSame('Asia/Damascus', Rule::zone());

        config()->set('app.timezone', 'UTC');
        $this->assertSame('2026-10-17', Rule::businessDay($lateUtc));
    }

    /** Dates, not hours: a day that is 25 hours long somewhere is still one day. */
    public function test_days_are_counted_on_dates_not_hours(): void
    {
        $this->assertSame(1, Rule::daysBetween('2026-10-31', '2026-11-01'));
        $this->assertSame(2, Rule::daysBetween('2026-10-31', '2026-11-02'));
        $this->assertSame(-1, Rule::daysBetween('2026-11-01', '2026-10-31'));
        $this->assertSame(0, Rule::daysBetween('2026-11-01', '2026-11-01'));
    }

    public function test_the_next_warning_is_six_hours_from_the_start_of_the_minute(): void
    {
        $sent = CarbonImmutable::parse('2026-10-18 10:20:35.250', 'UTC');

        $this->assertSame('2026-10-18 16:20:00', Rule::nextAfter($sent)->format('Y-m-d H:i:s'));
        $this->assertSame(6, Rule::INTERVAL_HOURS);
    }

    public function test_it_applies_to_the_two_stop_types_and_nothing_else(): void
    {
        $this->assertTrue(Rule::appliesTo('device_stop'));
        $this->assertTrue(Rule::appliesTo('device_temporary_stop'));
        foreach (['fault', 'stopped_device_reactivation', 'password_change', 'plan_change', 'new_activation', 'Device_Stop', ''] as $command) {
            $this->assertFalse(Rule::appliesTo($command), $command);
        }
    }
}
