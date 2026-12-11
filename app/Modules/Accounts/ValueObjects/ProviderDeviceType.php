<?php

declare(strict_types=1);

namespace App\Modules\Accounts\ValueObjects;

use App\Modules\Accounts\Enums\DeviceType;

/**
 * What kind of device a provider dish serial describes.
 *
 *     M…   ->  mini
 *     4…   ->  standard
 *     other ->  standard (the currently approved rule)
 *     none  ->  unknown
 *
 * Read from the PHYSICAL serial only. The company alias, the account number,
 * the ACC, the KIT and the UT say nothing about it: an `M`-numbered account
 * may hold a standard dish. Direct sync compares this with the account's
 * stored `device_type` and refuses on disagreement — it never writes it.
 */
final readonly class ProviderDeviceType
{
    public static function fromDishSerial(?string $serial): ?DeviceType
    {
        $normalized = SerialNumber::normalize((string) $serial);
        if ($normalized === '') {
            return null;
        }

        return str_starts_with($normalized, 'M') ? DeviceType::Mini : DeviceType::Standard;
    }
}
