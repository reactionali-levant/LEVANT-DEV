<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\ProviderSync;

/**
 * The rollout switch for direct sync: `PROVIDER_SYNC_MODE`.
 *
 *     off     nothing runs; the endpoint says sync is disabled
 *     shadow  everything is evaluated and recorded; no account field and no
 *             work item is touched
 *     live    the approved write happens
 *
 * Fails closed: anything that is not exactly `shadow` or `live` — unset, a
 * typo, a stray capital — is `off`.
 */
final class ProviderSyncMode
{
    public const OFF = 'off';

    public const SHADOW = 'shadow';

    public const LIVE = 'live';

    public static function current(): string
    {
        return self::from(config('starlink_helper.provider_sync.mode'));
    }

    public static function from(mixed $value): string
    {
        return in_array($value, [self::SHADOW, self::LIVE], true) ? $value : self::OFF;
    }
}
