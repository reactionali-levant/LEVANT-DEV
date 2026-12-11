<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\StopDueReminder;

use App\Modules\StarlinkIntake\Services\Commands\DeviceStopCommand;
use App\Modules\StarlinkIntake\Services\Commands\DeviceTemporaryStopCommand;
use App\Modules\StarlinkIntake\Services\ReactivationPayment\ReactivationPaymentRule;
use Carbon\CarbonImmutable;
use DateTimeInterface;

/**
 * When an open stop request earns a near-due reminder, and how often it is
 * repeated. Pure: the account is read by the caller and handed in raw.
 *
 * ## The window: 0–3 calendar days, inclusive
 *
 * The owner's examples were one, two and three days before the due date. A
 * stop filed ON the due date is more urgent than one filed the day before, so
 * it is included rather than left quieter. A due date already behind the
 * request's business day does not newly qualify: the line was billed before
 * the request existed.
 *
 * ## Calendar days, on the application calendar
 *
 * The same calendar `CurrentMonthDueDate` projects the due date on, so the two
 * cannot disagree about which day it is. Hours are never compared: a request
 * filed at 23:50 the day before is one day ahead, not ten minutes.
 *
 * ## Only the projected due date
 *
 * `payment_due_date` as `accounts:refresh-current-due-dates` keeps it — never
 * `payment_date`, and never a date inferred from anything else. Missing or
 * unreadable is no reminder.
 */
final class StopDueReminderRule
{
    public const WINDOW_DAYS = 3;

    public const INTERVAL_HOURS = 6;

    /** The two request types this applies to, by their canonical keys. */
    public const COMMANDS = [DeviceStopCommand::KEY, DeviceTemporaryStopCommand::KEY];

    public const QUALIFIES = 'qualifies';

    public const DUE_DATE_MISSING = 'payment_due_date_missing';

    public const DUE_DATE_UNREADABLE = 'payment_due_date_unreadable';

    public const DUE_DATE_PASSED = 'payment_due_date_passed';

    public const DUE_DATE_FAR = 'payment_due_date_far';

    public static function appliesTo(string $command): bool
    {
        return in_array($command, self::COMMANDS, true);
    }

    public static function zone(): string
    {
        return (string) config('app.timezone');
    }

    /** The day an instant belongs to, on the application calendar. */
    public static function businessDay(DateTimeInterface $at): string
    {
        return CarbonImmutable::instance($at)->setTimezone(self::zone())->format('Y-m-d');
    }

    /**
     * @param  mixed  $storedDueDate  the account's `payment_due_date` as stored: a `Y-m-d` string, a date object, or null
     * @return array{decision:string,payment_due_date:?string,days_until_due:?int}
     */
    public static function decide(string $businessDay, mixed $storedDueDate): array
    {
        if ($storedDueDate === null || $storedDueDate === '') {
            return ['decision' => self::DUE_DATE_MISSING, 'payment_due_date' => null, 'days_until_due' => null];
        }
        $due = ReactivationPaymentRule::calendarDate($storedDueDate);
        if ($due === null) {
            return ['decision' => self::DUE_DATE_UNREADABLE, 'payment_due_date' => null, 'days_until_due' => null];
        }

        $days = self::daysBetween($businessDay, $due);
        $decision = match (true) {
            $days < 0 => self::DUE_DATE_PASSED,
            $days > self::WINDOW_DAYS => self::DUE_DATE_FAR,
            default => self::QUALIFIES,
        };

        return ['decision' => $decision, 'payment_due_date' => $due, 'days_until_due' => $days];
    }

    /**
     * Whole calendar days from one `Y-m-d` to another, negative when the
     * second is earlier. Counted on UTC midnights, where no day is 23 or 25
     * hours long.
     */
    public static function daysBetween(string $from, string $to): int
    {
        $start = CarbonImmutable::createFromFormat('!Y-m-d', $from, 'UTC');
        $end = CarbonImmutable::createFromFormat('!Y-m-d', $to, 'UTC');

        return intdiv($end->getTimestamp() - $start->getTimestamp(), 86400);
    }

    /**
     * When the next warning is owed after one went out at `$at`: six hours on,
     * from the start of that minute.
     *
     * The minute is the scheduler's own resolution. Without it a warning sent
     * a few hundred milliseconds into one hourly run would be a few hundred
     * milliseconds too early for the run six hours later, and wait a seventh.
     */
    public static function nextAfter(DateTimeInterface $at): CarbonImmutable
    {
        return CarbonImmutable::instance($at)->startOfMinute()->addHours(self::INTERVAL_HOURS);
    }
}
