<?php

declare(strict_types=1);

namespace App\Platform\Telegram;

use RuntimeException;

/** A runtime maintenance change refused before anything was written; `codeName` is machine-readable. */
final class BotMaintenanceRefused extends RuntimeException
{
    public const FORBIDDEN = 'forbidden';

    /** A bot LEVANT does not let an administrator pause. */
    public const NOT_CONTROLLABLE = 'bot_not_controllable';

    public function __construct(public readonly string $codeName)
    {
        parent::__construct($codeName);
    }
}
