<?php

declare(strict_types=1);

namespace App\Modules\Accounts\ValueObjects;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use DateTimeZone;
use LogicException;

/**
 * The calendar the supplier's money is filed in: one IANA zone, Europe/Istanbul.
 *
 * ## Why not the application's timezone
 *
 * `APP_TIMEZONE` defaults to UTC, and the supplier, LEVANT's finance people and
 * the supplier's daily invoice all live on Turkey/Syria time (UTC+3 all year).
 * Filed in UTC, a payment registered at 00:30 on 1 October local time — 21:30
 * on 30 September UTC — landed on 30 September, in September, and left
 * October's first daily invoice short by its amount. Changing the application
 * timezone would move every other timestamp in the platform with it, so this
 * one financial domain names its own calendar instead.
 *
 * ## What it decides, and what it does not
 *
 * It turns an INSTANT into a DAY and a MONTH: `paid_on` and `billing_month`
 * (always `Y-m` of `paid_on`), from the verified provider payment time or else
 * the capture time; the daily and monthly grouping that reads them; the
 * dashboard's finance days; the day a registration is shown and exported as.
 * It never converts a calendar DATE the provider already stated — an invoice
 * due date or a billing cycle start is a date, not an instant, and has no zone
 * to convert from. The browser's zone is never consulted.
 *
 * Instants are still STORED as the application stores them; only the day an
 * instant belongs to is decided here.
 */
final class ProviderBillingBusinessTime
{
    public const CANONICAL = 'Europe/Istanbul';

    /**
     * The zone, from `accounts.provider_billing.business_timezone`.
     *
     * An invalid value refuses loudly rather than falling back to UTC: filing
     * money on the wrong calendar is silent, and silence is the failure this
     * class exists to end.
     */
    public static function zone(): string
    {
        $zone = (string) config('accounts.provider_billing.business_timezone', self::CANONICAL);
        if (! in_array($zone, DateTimeZone::listIdentifiers(), true)) {
            throw new LogicException("accounts.provider_billing.business_timezone [{$zone}] is not an IANA timezone");
        }

        return $zone;
    }

    /** The instant, on the business calendar. */
    public static function local(CarbonInterface $instant): CarbonImmutable
    {
        return CarbonImmutable::instance($instant)->setTimezone(self::zone());
    }

    /** The DAY an instant belongs to — midnight on the business calendar. */
    public static function day(CarbonInterface $instant): CarbonImmutable
    {
        return self::local($instant)->startOfDay();
    }

    /** `Y-m` of that day. */
    public static function month(CarbonInterface $instant): string
    {
        return self::local($instant)->format('Y-m');
    }

    /** The current business month, for a page that has to open on one. */
    public static function currentMonth(?CarbonInterface $now = null): string
    {
        return self::month($now ?? CarbonImmutable::now());
    }

    /**
     * An instant as the application stores it.
     *
     * Eloquent writes a Carbon's WALL CLOCK and drops its offset, so an
     * instant stated at +03:00 — the provider's own `paymentDate` with an
     * offset, or a registration time edited on the ledger page, which shows
     * instants on the business calendar — was stored three hours off. Every
     * instant this domain writes goes through here first.
     */
    public static function forStorage(?CarbonInterface $instant): ?CarbonImmutable
    {
        return $instant === null ? null
            : CarbonImmutable::instance($instant)->setTimezone((string) config('app.timezone'));
    }

    /** An instant for display: ISO-8601 carrying the business offset. */
    public static function iso(?CarbonInterface $instant): ?string
    {
        return $instant === null ? null : self::local($instant)->toIso8601String();
    }
}
