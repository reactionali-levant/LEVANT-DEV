<?php

declare(strict_types=1);

namespace App\Modules\Accounts\ValueObjects;

use Carbon\CarbonImmutable;

/**
 * تاريخ الاستحقاق — the day one billing cycle fell due.
 *
 * Composed from two facts that are both snapshotted on the row: the cycle
 * (`billing_period_month`, read from the account's payment attempts) and the
 * account's own `billingDayOfMonth` as the provider stated it for the SELECTED
 * ACC.
 *
 * ## Computed once, then stored
 *
 * Never composed at display or export time. Joining a stored day to the
 * wall-clock month would make a historical row mean something different every
 * month it is opened — which is exactly the defect the legacy `due_date` column
 * already carries, and the reason this is a separate field rather than a
 * repurposing of it.
 *
 * ## It is not the invoice's due date
 *
 * `provider_billing_entry_invoices.due_date` is what Starlink printed on an
 * invoice, and it arrives only when attribution succeeds — which, under the
 * register-then-pay workflow, is usually not at registration. This is the
 * business cycle's due date and is available immediately.
 */
final readonly class BillingDueDate
{
    /**
     * The highest billing day Starlink issues.
     *
     * A confirmed provider invariant, and it is what makes the composition an
     * exact join: every valid day exists in every month, so there is no
     * short-February case and no month-end fallback.
     */
    public const PROVIDER_MAX_DAY = 28;

    /**
     * The cycle month joined to the account's billing day, or null.
     *
     * @param  mixed  $day  the provider's `billingDayOfMonth`, in any serialisation
     */
    public static function compose(string $month, mixed $day): ?CarbonImmutable
    {
        if (! ProviderBillingPeriod::isMonth($month)) {
            return null;
        }

        $dayOfMonth = self::day($day);
        if ($dayOfMonth === null) {
            return null;
        }

        /*
         * An exact join, with no arithmetic to get wrong.
         *
         * Every day Starlink issues is 1-28, so it exists in every month —
         * February included, leap year or not. `createFromFormat` on the
         * composed string either parses that exact day or the month was not a
         * month, and there is no case where the result can land outside the
         * cycle it belongs to.
         *
         * This replaced a month-end CLAMP. `min($day, $daysInMonth)` was
         * defensible while 31 looked like a value the provider could send;
         * confirmed it cannot, it became silent repair of evidence that is
         * wrong — and a broken provider document turned into a confident due
         * date is exactly the failure this field exists to avoid.
         */
        $date = CarbonImmutable::createFromFormat('Y-m-d', sprintf('%s-%02d', $month, $dayOfMonth));

        return $date instanceof CarbonImmutable ? $date->startOfDay() : null;
    }

    /**
     * A calendar day of the month, 1–31, or null.
     *
     * The provider sends a JSON number and a client may serialise it as a
     * string; both are the same day. Anything else is not one, and there is no
     * default — the 1st is the tempting fallback and would be wrong on every
     * account whose cycle starts elsewhere, while looking like a real date in a
     * column managers reconcile against.
     */
    public static function day(mixed $raw): ?int
    {
        if (is_int($raw)) {
            return self::inRange($raw);
        }

        // Digits only: `7.5` is not a day, and `(int) '7.5'` would silently make
        // it one.
        if (is_string($raw) && preg_match('/^\d{1,2}$/', trim($raw)) === 1) {
            return self::inRange((int) trim($raw));
        }

        return null;
    }

    /**
     * 1-28, and the ceiling is the PROVIDER's rather than the calendar's.
     *
     * Starlink never issues a billing day past the 28th. So 29, 30 and 31 are
     * refused here even though all three are real calendar days: a provider
     * document stating one is wrong about something, and the useful answer is
     * an unresolved due date somebody looks at rather than a plausible date
     * nobody questions.
     */
    private static function inRange(int $day): ?int
    {
        return $day >= 1 && $day <= self::PROVIDER_MAX_DAY ? $day : null;
    }
}
