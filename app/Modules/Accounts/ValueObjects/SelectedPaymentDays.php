<?php

declare(strict_types=1);

namespace App\Modules\Accounts\ValueObjects;

use Carbon\CarbonImmutable;
use InvalidArgumentException;
use Throwable;

/**
 * The payment days an export was narrowed to, if any.
 *
 * The supplier sends LEVANT one invoice per day listing what they actually paid
 * that day, so the unit a person reconciles against is a DAY — and the useful
 * export is usually two or three of them rather than a whole month. This is the
 * parsed, validated form of that selection.
 *
 * ## Absent is not empty
 *
 * No parameter, and an empty list, both mean the whole month. That is every
 * existing caller's behaviour and it stays the default: a financial export that
 * quietly started returning a subset would be believed.
 *
 * ## Full dates, never day numbers
 *
 * `8` is ambiguous — it is a different day in every month and a different month
 * in every year — and the value it would silently select is money. The contract
 * is `YYYY-MM-DD` and nothing else parses.
 *
 * ## Refused, never dropped
 *
 * A date that does not parse, or that falls outside the month being exported,
 * is a 422 rather than a value skipped on the way to the query. Skipping one
 * silently widens the file by a day the operator believed they had excluded, or
 * narrows it by one they believed they had picked; either way the number at the
 * bottom is wrong and nothing said so.
 *
 * The out-of-month rule is not arbitrary strictness: `billing_month` is `Y-m` of
 * `paid_on` by construction (see `ProviderBillingPeriod`), so a day outside the
 * exported month cannot select a row in this file. It would be a selection that
 * looks applied and does nothing.
 */
final readonly class SelectedPaymentDays
{
    public const ERR_INVALID = 'invalid_export_dates';

    /**
     * One calendar month's worth, which is all that can ever be reached.
     *
     * Every accepted date is inside one month and the list is deduplicated, so
     * thirty-one is the true ceiling rather than a policy. It is checked
     * against the RAW input as well, before any parsing, so a caller cannot
     * make the server walk an arbitrarily long array to be told no.
     */
    private const MAX = 31;

    /** @param list<string> $dates unique and ascending, all inside one month */
    private function __construct(public array $dates) {}

    /** The whole month: what every caller had before this existed. */
    public static function none(): self
    {
        return new self([]);
    }

    /**
     * Parse what a client sent, against the month it is exporting.
     *
     * `$month` is trusted only as far as its shape. When it is not a real
     * `Y-m` this returns `none()` and says nothing — the ledger refuses the
     * month itself a moment later with `invalid_billing_month`, which is the
     * more specific answer. Reporting a date problem for a request whose month
     * is nonsense would send somebody looking at the wrong parameter.
     *
     * @throws InvalidArgumentException ERR_INVALID
     */
    public static function fromRequest(mixed $raw, string $month): self
    {
        if ($raw === null || $raw === '' || $raw === []) {
            return self::none();
        }

        // A list, not a scalar. `?paid_on_dates=2026-09-08` is a malformed use
        // of an array contract, and guessing at it would make the shape of a
        // financial filter depend on how a client happened to serialise it.
        if (! is_array($raw)) {
            throw new InvalidArgumentException(self::ERR_INVALID);
        }

        if (count($raw) > self::MAX) {
            throw new InvalidArgumentException(self::ERR_INVALID);
        }

        if (! ProviderBillingPeriod::isMonth($month)) {
            return self::none();
        }

        $dates = [];
        foreach ($raw as $candidate) {
            $dates[] = self::day($candidate, $month);
        }

        $dates = array_values(array_unique($dates));
        sort($dates);

        return new self($dates);
    }

    /**
     * One real calendar day, inside `$month`.
     *
     * @throws InvalidArgumentException ERR_INVALID
     */
    private static function day(mixed $candidate, string $month): string
    {
        if (! is_string($candidate) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $candidate) !== 1) {
            throw new InvalidArgumentException(self::ERR_INVALID);
        }

        try {
            $date = CarbonImmutable::createFromFormat('Y-m-d', $candidate);
        } catch (Throwable) {
            throw new InvalidArgumentException(self::ERR_INVALID);
        }

        // `createFromFormat` is lenient about impossible dates — `2026-02-31`
        // becomes March 3rd. Round-tripping is the cheap way to insist on a day
        // that exists.
        if (! $date instanceof CarbonImmutable || $date->format('Y-m-d') !== $candidate) {
            throw new InvalidArgumentException(self::ERR_INVALID);
        }

        if ($date->format('Y-m') !== $month) {
            throw new InvalidArgumentException(self::ERR_INVALID);
        }

        return $candidate;
    }
}
