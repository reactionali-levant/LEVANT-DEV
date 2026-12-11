<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Enums;

enum FailurePromptStatus: string
{
    case Sending = 'sending';
    case Ready = 'ready';
    case Consumed = 'consumed';
    case Closed = 'closed';
    case Abandoned = 'abandoned';

    public function isActive(): bool
    {
        return $this === self::Sending || $this === self::Ready;
    }

    public function activeSlot(): ?int
    {
        return $this->isActive() ? 1 : null;
    }
}
