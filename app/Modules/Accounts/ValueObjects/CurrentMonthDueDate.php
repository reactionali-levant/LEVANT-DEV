<?php

declare(strict_types=1);

namespace App\Modules\Accounts\ValueObjects;

use Carbon\CarbonImmutable;

/**
 * `payment_due_date`: the provider's billing day, in the CURRENT calendar month.
 *
 * The server twin of `currentMonthDueDate()` in `extension/ops/report-values.js`,
 * and the same rule the legacy report's DUE_DATE line carries:
 *
 *     billing day 13, today 26 September 2026   ->  2026-09-13
 *     billing day 31, today in February          ->  the month's last day
 *
 * A day that has already passed this month is NOT rolled into next month —
 * that is the next occurrence of the day, not what the field means, and it was
 * a defect the report shipped with once.
 *
 * "Today" is taken in the application timezone and built from calendar parts,
 * never by shifting an instant, so the date cannot move across midnight.
 */
final readonly class CurrentMonthDueDate
{
    /** `Y-m-d`, or null for a day that is not 1–31. */
    public static function for(mixed $billingDay, CarbonImmutable $now): ?string
    {
        if (is_string($billingDay) && preg_match('/^\d{1,2}$/', trim($billingDay)) === 1) {
            $billingDay = (int) trim($billingDay);
        }
        if (! is_int($billingDay) || $billingDay < 1 || $billingDay > 31) {
            return null;
        }

        $today = $now->setTimezone((string) config('app.timezone'));
        $lastDay = (int) $today->endOfMonth()->format('j');

        return sprintf('%04d-%02d-%02d', (int) $today->format('Y'), (int) $today->format('n'), min($billingDay, $lastDay));
    }
}
