<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\InventoryDrift;

use Carbon\CarbonImmutable;

/**
 * A timestamp as LEVANT stores it: a naive string in the application's
 * timezone (`now()` formatted on write). Read back in that timezone and
 * compared in UTC, so a ledger time carrying its own offset compares against
 * the instant the row really names.
 */
final class StoredTime
{
    public static function parse(string $raw): CarbonImmutable
    {
        return CarbonImmutable::parse($raw, (string) config('app.timezone', 'UTC'))->utc();
    }

    public static function parseOrNull(mixed $raw): ?CarbonImmutable
    {
        return $raw === null || $raw === '' ? null : self::parse((string) $raw);
    }

    /** An instant as a stored value, for a `WHERE` against a stored column. */
    public static function toStored(CarbonImmutable $instant): string
    {
        return $instant->setTimezone((string) config('app.timezone', 'UTC'))->format('Y-m-d H:i:s');
    }

    public static function iso(CarbonImmutable $instant): string
    {
        return $instant->utc()->format('Y-m-d\TH:i:s\Z');
    }
}
