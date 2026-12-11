<?php

declare(strict_types=1);

namespace App\Modules\Accounts\ValueObjects;

use Carbon\CarbonImmutable;
use Throwable;

/**
 * A calendar date as the provider stated it. Never a partial parse, never `now()`.
 *
 * ## Why this is not `CarbonImmutable::parse()`
 *
 * Starlink sends `2026-08-28T00:00:00` — a local midnight with no offset. Parsed
 * loosely and then moved to another zone, that becomes 27 August, and the
 * billing month with it. `config/app.php` currently defaults `APP_TIMEZONE` to
 * UTC, so a naive parse happens to be right today; it is right because of an
 * environment variable rather than because of the code, and nobody reviewing a
 * billing change would think to check a timezone default. The date part is taken
 * by pattern and constructed explicitly, so the answer does not depend on a
 * setting at all.
 *
 * ## The round trip is the whole point
 *
 * `createFromFormat('Y-m-d', '2026-02-31')` does not fail. It returns 3 March.
 * So does day `00`, and month `13` becomes next January. Comparing the formatted
 * result against the input is what turns a date that cannot exist into a refusal
 * instead of a confident answer about the wrong month.
 *
 * That rule is not new here: `ProviderBillingLedgerController::calendarDate()`
 * already round-trips for the same reason. It lives in a value object now
 * because there are two callers with different inputs — that one anchors on a
 * bare `YYYY-MM-DD`, and a provider cycle date carries a time component — and a
 * financial guard copied into a second private method is a guard that will
 * eventually only be fixed in one of them.
 */
final readonly class ProviderCycleDate
{
    /**
     * The calendar date at the head of a provider timestamp, or null.
     *
     * Accepts `2026-08-28` and `2026-08-28T00:00:00` as the same fact: a cycle
     * boundary is a DAY, and refusing the bare form — which the payment-attempt
     * reader deliberately does, because it orders instants — would reject a
     * perfectly good cycle for having no clock on it.
     */
    public static function read(mixed $raw): ?CarbonImmutable
    {
        if (! is_string($raw) || preg_match('/^(\d{4}-\d{2}-\d{2})(?:[T ].*)?$/', $raw, $m) !== 1) {
            return null;
        }

        try {
            $date = CarbonImmutable::createFromFormat('Y-m-d', $m[1], 'UTC');
        } catch (Throwable) {
            return null;
        }

        // Round-tripped: `createFromFormat` turns `2026-02-31` into March 3rd.
        return ($date instanceof CarbonImmutable && $date->format('Y-m-d') === $m[1])
            ? $date->startOfDay()
            : null;
    }
}
