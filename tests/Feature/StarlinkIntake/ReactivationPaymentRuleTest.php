<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Modules\Accounts\Models\StarlinkOperationEvent as Event;
use App\Modules\StarlinkIntake\Services\ReactivationPayment\ReactivationPaymentRule as Rule;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The overdue rule on its own, every date frozen: a payment is owed when
 * `payment_due_date` is STRICTLY before the Europe/Istanbul day the line was
 * reactivated. Nothing here reads the wall clock — the instant compared is the
 * one each case names.
 */
final class ReactivationPaymentRuleTest extends TestCase
{
    /**
     * @return array<string,array{string,string,string}> reactivation instant (UTC), due date, decision
     */
    public static function cases(): array
    {
        return [
            // 12:00 Istanbul on 23 September.
            'A: due yesterday' => ['2026-09-23 09:00:00', '2026-09-22', Rule::REQUIRED],
            'B: due today' => ['2026-09-23 09:00:00', '2026-09-23', Rule::NOT_OVERDUE],
            'C: due tomorrow' => ['2026-09-23 09:00:00', '2026-09-24', Rule::NOT_OVERDUE],
            // 1 October in Istanbul, after a 30 September due date.
            'D: month boundary' => ['2026-10-01 09:00:00', '2026-09-30', Rule::REQUIRED],
            // 1 January in Istanbul, after a 31 December due date.
            'E: year boundary' => ['2027-01-01 09:00:00', '2026-12-31', Rule::REQUIRED],
            // 21:30 UTC on the 20th is 00:30 on the 21st in Istanbul: the
            // UTC date would call this "on the due date"; Istanbul's does not.
            'F: UTC still on the due date, Istanbul past it' => ['2026-09-20 21:30:00', '2026-09-20', Rule::REQUIRED],
            // And the control: 20:30 UTC is 23:30 on the 20th in Istanbul.
            'F: both calendars still on the due date' => ['2026-09-20 20:30:00', '2026-09-20', Rule::NOT_OVERDUE],
            // 1 October 01:30 Istanbul while UTC is still 30 September.
            'F: month boundary only in Istanbul' => ['2026-09-30 22:30:00', '2026-09-30', Rule::REQUIRED],
        ];
    }

    #[DataProvider('cases')]
    public function test_the_due_date_is_compared_with_the_istanbul_day_of_the_reactivation(string $utc, string $due, string $decision): void
    {
        $answer = Rule::decide(CarbonImmutable::parse($utc, 'UTC'), Event::TIME_CLIENT, CarbonImmutable::parse($due));

        $this->assertSame($decision, $answer['decision']);
        $this->assertSame($due, $answer['payment_due_date']);
        $this->assertSame('Europe/Istanbul', $answer['business_timezone']);
    }

    public function test_the_day_recorded_is_istanbul_s(): void
    {
        $answer = Rule::decide(CarbonImmutable::parse('2026-09-30 22:30:00', 'UTC'), Event::TIME_CLIENT, CarbonImmutable::parse('2026-09-30'));

        $this->assertSame('2026-10-01', $answer['reactivated_on']);
    }

    public function test_the_wall_clock_is_never_read(): void
    {
        $this->travelTo(CarbonImmutable::parse('2031-05-05 12:00:00', 'UTC'));

        $this->assertSame(Rule::NOT_OVERDUE, Rule::decide(CarbonImmutable::parse('2026-09-23 09:00:00', 'UTC'), Event::TIME_SERVER, CarbonImmutable::parse('2026-09-23'))['decision']);
    }

    /** H: no due date is never invented — absent, empty, or not a calendar date at all. */
    public function test_no_due_date_is_never_invented(): void
    {
        $at = CarbonImmutable::parse('2026-09-23 09:00:00', 'UTC');

        $this->assertSame(Rule::DUE_DATE_MISSING, Rule::decide($at, Event::TIME_CLIENT, null)['decision']);
        $this->assertSame(Rule::DUE_DATE_MISSING, Rule::decide($at, Event::TIME_CLIENT, '')['decision']);
        foreach (['not-a-date', '2026-02-31', '20-09-2026', '2026-9-1', '0000-00-00'] as $unreadable) {
            $this->assertSame(Rule::DUE_DATE_UNREADABLE, Rule::decide($at, Event::TIME_CLIENT, $unreadable)['decision'], $unreadable);
        }
    }

    /** The stored value is read as its own date part, whichever shape the driver returns. */
    public function test_a_stored_date_reads_as_its_calendar_date(): void
    {
        $at = CarbonImmutable::parse('2026-09-23 09:00:00', 'UTC');

        $this->assertSame(Rule::REQUIRED, Rule::decide($at, Event::TIME_CLIENT, '2026-09-22')['decision']);
        $this->assertSame(Rule::REQUIRED, Rule::decide($at, Event::TIME_CLIENT, '2026-09-22 00:00:00')['decision']);
        $this->assertSame('2026-09-22', Rule::decide($at, Event::TIME_CLIENT, '2026-09-22 00:00:00')['payment_due_date']);
    }

    /** A time LEVANT could not trust is only an upper bound on when the line came back. */
    public function test_an_untrusted_reactivation_time_decides_nothing(): void
    {
        $answer = Rule::decide(CarbonImmutable::parse('2026-09-23 09:00:00', 'UTC'), Event::TIME_RECEIVED, CarbonImmutable::parse('2026-09-01'));

        $this->assertSame(Rule::TIME_UNTRUSTED, $answer['decision']);
        // The control: the same facts with a trusted time are owed.
        $this->assertSame(Rule::REQUIRED, Rule::decide(CarbonImmutable::parse('2026-09-23 09:00:00', 'UTC'), Event::TIME_CLIENT, CarbonImmutable::parse('2026-09-01'))['decision']);
    }

    public function test_the_due_date_is_a_calendar_date_and_is_never_shifted(): void
    {
        // Midnight UTC on the 23rd is 03:00 Istanbul on the 23rd: still the same date, so not overdue.
        $answer = Rule::decide(CarbonImmutable::parse('2026-09-23 09:00:00', 'UTC'), Event::TIME_CLIENT, CarbonImmutable::parse('2026-09-23 00:00:00', 'UTC'));

        $this->assertSame('2026-09-23', $answer['payment_due_date']);
        $this->assertSame(Rule::NOT_OVERDUE, $answer['decision']);
    }
}
