<?php

declare(strict_types=1);

namespace App\Modules\Accounts\ValueObjects;

use Carbon\CarbonImmutable;
use Throwable;

/**
 * A Starlink timestamp, read one explicit way.
 *
 *  - **An explicit zone is respected exactly** — `Z`, `+00:00`, `+03:00`,
 *    `-0200`: the string names its own instant.
 *  - **No zone means UTC.** Starlink's `paymentDate` arrives offset-less
 *    (`2026-09-09T12:48:16.534925`). It was read through a bare
 *    `CarbonImmutable::parse()`, which resolves such a string in the PROCESS
 *    timezone — `APP_TIMEZONE` — so the financial meaning of every captured
 *    payment depended on an environment variable nobody reviewing billing
 *    would think to check. UTC is what that default has always been in
 *    production, so this preserves the current interpretation and removes the
 *    dependence. Reading Starlink's offset-less times as anything else needs
 *    live evidence and is its own correction.
 *
 * This decides the INSTANT only. Which business day it belongs to is
 * `ProviderBillingBusinessTime`'s (Europe/Istanbul); a date-only field such as
 * an invoice due date is taken as the calendar date the provider stated and is
 * never moved onto that calendar.
 */
final class ProviderTimestamp
{
    /** The instant, or null for anything absent or unreadable — never a guess. */
    public static function parse(mixed $raw): ?CarbonImmutable
    {
        if (! is_string($raw) || trim($raw) === '') {
            return null;
        }

        try {
            // The zone argument applies only when the string names none.
            return CarbonImmutable::parse(trim($raw), 'UTC');
        } catch (Throwable) {
            // Unparseable is the same as absent. A financial date guessed from
            // a malformed string is worse than a blank cell.
            return null;
        }
    }
}
