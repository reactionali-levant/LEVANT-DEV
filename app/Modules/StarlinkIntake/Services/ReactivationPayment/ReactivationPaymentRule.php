<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\ReactivationPayment;

use App\Modules\Accounts\Models\StarlinkOperationEvent as Event;
use App\Modules\Accounts\ValueObjects\ProviderBillingBusinessTime;
use Carbon\CarbonImmutable;
use DateTimeInterface;

/**
 * Whether a confirmed reactivation leaves the supplier a payment to make.
 *
 *     payment_due_date  <  the business day the line was reactivated
 *
 * Strictly before. A line reactivated ON its due date is reactivated inside
 * the supplier's normal run for that date; only one reactivated after it has
 * missed that run.
 *
 * A safety net, not an accounting system (owner decision, 2026-10-01): a rare
 * card for a payment that turns out not to be needed is acceptable — the
 * supplier sees that and pays nothing — while precision Starlink does not
 * expose is not to be pretended.
 *
 * ## Which day
 *
 * The day the line came back, on the supplier's calendar (Europe/Istanbul,
 * `ProviderBillingBusinessTime`); the calendar date decides, never the hour.
 *
 *  - A reactivation LEVANT recorded is judged on its own trusted time — today
 *    for every reactivation evaluated as it happens, and the same answer when
 *    proof arrives later: an unverified one confirmed by a sync hours on, or
 *    an event the Extension's outbox delivered the next day, is judged on the
 *    day of the reactivation, never on the day LEVANT learned it.
 *  - A reactivation made outside LEVANT has no time Starlink tells us; it is
 *    judged on the day the sync OBSERVED the line back, and nothing tries to
 *    reconstruct the provider's instant.
 *
 * ## Which due date
 *
 * `payment_due_date` exactly as the account holds it when the rule runs — a
 * calendar date, never moved across zones, and never checked for freshness
 * here. Since 2026-10-17 the daily `accounts:refresh-current-due-dates` keeps
 * it in the current month for every account, synced or not; only when that
 * has not run (no scheduler, or the minutes after midnight) can an account
 * still hold last month's billing day, and the card that may produce is the
 * accepted trade-off (owner decision, 2026-10-01). No extra provider read is
 * made to refresh it.
 *
 * ## What it refuses to decide on
 *
 * It never invents a date, and every refusal is a reason, not a guess:
 *
 *  - no due date on the account, or one that does not read as a calendar date;
 *  - a reactivation time LEVANT does not trust (`received`): the Extension's
 *    clock was off, so the time is only an upper bound on when it happened.
 */
final class ReactivationPaymentRule
{
    public const REQUIRED = 'required';

    public const NOT_OVERDUE = 'not_overdue';

    public const DUE_DATE_MISSING = 'payment_due_date_missing';

    public const DUE_DATE_UNREADABLE = 'payment_due_date_unreadable';

    public const TIME_UNTRUSTED = 'reactivation_time_untrusted';

    /**
     * @param  mixed  $paymentDueDate  the account's stored value, raw: a `Y-m-d` string, a date object, or null
     * @return array{decision:string,reactivated_on:?string,payment_due_date:?string,business_timezone:string}
     */
    public static function decide(DateTimeInterface $reactivatedAt, string $timeSource, mixed $paymentDueDate): array
    {
        $zone = ProviderBillingBusinessTime::zone();
        $answer = static fn (string $decision, ?string $day, ?string $due): array => [
            'decision' => $decision,
            'reactivated_on' => $day,
            'payment_due_date' => $due,
            'business_timezone' => $zone,
        ];

        $due = self::calendarDate($paymentDueDate);
        if ($timeSource === Event::TIME_RECEIVED) {
            return $answer(self::TIME_UNTRUSTED, null, $due);
        }
        $day = ProviderBillingBusinessTime::day(CarbonImmutable::instance($reactivatedAt))->format('Y-m-d');
        if ($paymentDueDate === null || $paymentDueDate === '') {
            return $answer(self::DUE_DATE_MISSING, $day, null);
        }
        if ($due === null) {
            return $answer(self::DUE_DATE_UNREADABLE, $day, null);
        }

        // `Y-m-d` strings order as their dates do.
        return $answer($due < $day ? self::REQUIRED : self::NOT_OVERDUE, $day, $due);
    }

    /**
     * The stored value as a `Y-m-d` calendar date — its own date part, never
     * shifted across zones — or null when it is not a real calendar date.
     */
    public static function calendarDate(mixed $value): ?string
    {
        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d');
        }
        if (! is_string($value) || preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:[ T][0-9:.]+)?$/', trim($value), $m) !== 1) {
            return null;
        }

        return checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? "{$m[1]}-{$m[2]}-{$m[3]}" : null;
    }
}
