<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Enums;

enum ActivationStatus: string
{
    case WaitingForAccount = 'waiting_for_account';
    case Pending = 'pending';
    case AwaitingFailureReason = 'awaiting_failure_reason';
    case DispatchFailed = 'dispatch_failed';
    case Activated = 'activated';
    case Failed = 'failed';
    case Cancelled = 'cancelled';

    public function isActive(): bool
    {
        return match ($this) {
            self::WaitingForAccount, self::Pending, self::AwaitingFailureReason, self::DispatchFailed => true,
            self::Activated, self::Failed, self::Cancelled => false,
        };
    }

    public function activeSlot(): ?int
    {
        return $this->isActive() ? 1 : null;
    }
}
