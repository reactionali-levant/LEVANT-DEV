<?php

declare(strict_types=1);

namespace App\Modules\Accounts\ValueObjects;

use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * Which DAY and MONTH a supplier payment belongs to, and which invoice it names.
 *
 * ## Two facts, kept apart
 *
 * `dueDate` says WHICH invoice was being paid. `paidOn` and `month` say WHEN
 * the payment happened. Conflating them is what produced every date bug this
 * feature has had, so they are separate fields with separate sources.
 *
 * ## The day, and how it has moved
 *
 * The supplier sends LEVANT one invoice per day listing what they actually paid
 * that day, so that day is the reconciliation unit. It arrives from the
 * provider's own `paymentDate` through `onProviderPaymentDay()` — and only from
 * a payment already verified by public id and `Captured` status.
 *
 * Two earlier answers were wrong and are worth recording, because each looked
 * obviously right at the time:
 *
 *  1. the CAPTURE instant. Correct whenever the two agree, silently wrong when
 *     they do not — a payment taken at 22:10 on 30 September and registered on
 *     1 October landed in October and left September short by its amount.
 *  2. the INVOICE DUE DATE. Wrong in the other direction: an April invoice
 *     settled in September was filed in April, months from the money, and no
 *     daily total could be matched against the supplier's paper.
 *
 * `forCapture()` still uses the capture instant, and that is deliberate: it is
 * the fallback for a capture with no verified provider payment, which is how
 * every historical row was filed.
 *
 * Either instant becomes a DAY on the business calendar
 * (`ProviderBillingBusinessTime`, Europe/Istanbul), never the application's.
 *
 * ## The month is derived, never received
 *
 * A client may not name a billing month, and there is no field for it. It is
 * always `Y-m` of `paidOn` — the two move together by construction, which is
 * the invariant the 2026-09-08 refile migration established and the one every
 * read depends on. A client that could name its own month could file this
 * month's spending into a period finance had already closed.
 *
 * ## The window
 *
 * Eighteen months back, three forward, applied to the DUE DATE a client sends.
 * Wide enough for a genuinely old invoice and for a provider that publishes a
 * due date early; narrow enough that a typo of `2019` or `2031` cannot quietly
 * create a period nobody reconciles.
 *
 * It deliberately does not apply to a provider payment date: that is a verified
 * provider fact rather than something typed, and a suspended account settling a
 * year-old bill is exactly the case this exists for.
 */
final readonly class ProviderBillingPeriod
{
    public const ERR_OUT_OF_WINDOW = 'invalid_billing_due_date';

    private const MONTHS_BACK = 18;

    private const MONTHS_FORWARD = 3;

    private function __construct(
        public CarbonImmutable $dueDate,
        public string $month,
        /** The DAY this payment belongs to. `Y-m` of it is `$month`, always. */
        public CarbonImmutable $paidOn,
    ) {}

    /**
     * The invoice being paid, and the fallback day for when it was paid.
     *
     * `$now` is the accepted CAPTURE instant. It supplies the day and month
     * only until a verified provider payment replaces them through
     * `onProviderPaymentDay()` — which is the ordinary path, and this is the
     * answer for a capture that has no attribution block at all.
     *
     * The due date keeps its own meaning and its own column: it says WHICH
     * invoice was paid, and it is validated to a believable window here so a
     * typo cannot land eighteen months away.
     *
     * The month is derived and never received. Only its source moves.
     *
     * @throws InvalidArgumentException ERR_OUT_OF_WINDOW
     */
    public static function forCapture(string $rawDate, ?CarbonImmutable $now = null): self
    {
        $now = $now ?? CarbonImmutable::now();

        try {
            $due = CarbonImmutable::createFromFormat('Y-m-d', $rawDate);
        } catch (\Throwable) {
            throw new InvalidArgumentException(self::ERR_OUT_OF_WINDOW);
        }

        // createFromFormat is lenient about impossible dates — `2026-02-31`
        // silently becomes March 3rd. Round-tripping is the cheap way to insist
        // the caller sent a real calendar day.
        if ($due === false || $due->format('Y-m-d') !== $rawDate) {
            throw new InvalidArgumentException(self::ERR_OUT_OF_WINDOW);
        }

        $due = $due->startOfDay();

        if ($due->lessThan($now->subMonths(self::MONTHS_BACK)->startOfMonth())
            || $due->greaterThan($now->addMonths(self::MONTHS_FORWARD)->endOfMonth())) {
            throw new InvalidArgumentException(self::ERR_OUT_OF_WINDOW);
        }

        /*
         * The day and month of the CAPTURE, on the business calendar
         * (`ProviderBillingBusinessTime`, Europe/Istanbul) — the calendar the
         * supplier's daily invoice is dated in. In the application's UTC a
         * capture at 00:30 local on the 1st was filed on the last day of the
         * previous month. `recorded_at` keeps the instant; only the day it
         * belongs to is decided here, and `Y-m` of that day is the month.
         */
        $paidOn = ProviderBillingBusinessTime::day($now);

        return new self($due, $paidOn->format('Y-m'), $paidOn);
    }

    /**
     * The same invoice, refiled onto the day the PROVIDER actually took the money.
     *
     * The supplier sends LEVANT one invoice per day listing what they paid that
     * day, so that day is the reconciliation unit — and the capture instant is
     * only the same thing when nobody registers a payment the next morning.
     * A payment taken at 22:10 on 30 September and typed in on 1 October was
     * landing in October and leaving September short by its amount.
     *
     * The due date is untouched: it says WHICH invoice was settled, and an
     * invoice due in April paid in September is exactly the case this exists
     * for. Only the day and month move, and they move together — `Y-m` of
     * `paidOn` is `month`, which is the invariant the refile migration
     * established and the one every read depends on.
     *
     * Called only with a payment already verified by public id and status
     * `Captured`; see ProviderInvoiceAttributionResolver.
     */
    public function onProviderPaymentDay(CarbonImmutable $paidAt): self
    {
        /*
         * Converted onto the business calendar first.
         *
         * The provider states some timestamps with an offset and some without;
         * whatever instant it is, the day boundary is the one the supplier's
         * invoice and LEVANT's finance people use — Europe/Istanbul, not the
         * application's UTC. A payment at 01:30 local would otherwise land on
         * the previous day, and on the last of the month in the previous month.
         */
        $paidOn = ProviderBillingBusinessTime::day($paidAt);

        return new self($this->dueDate, $paidOn->format('Y-m'), $paidOn);
    }

    /** Whether a string is a month this ledger could hold. Used by the read side. */
    public static function isMonth(string $candidate): bool
    {
        return preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $candidate) === 1;
    }
}
