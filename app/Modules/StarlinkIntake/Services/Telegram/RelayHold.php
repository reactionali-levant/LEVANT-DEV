<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\Telegram;

/** What one bot update may send to its requester's support relay (`IntakeRelayPolicy`). */
final readonly class RelayHold
{
    public function __construct(
        /** Nothing this update carries — the requester's message, any bot reply — reaches the relay. */
        public bool $update,
        /** A request draft this update opens is held for as long as it exists. */
        public bool $newDraft,
    ) {}
}
