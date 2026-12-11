<?php

declare(strict_types=1);

namespace Tests\Unit\StarlinkIntake;

use App\Modules\StarlinkIntake\Enums\ActivationStatus;
use App\Modules\StarlinkIntake\Enums\FailurePromptStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ActivationStatusTest extends TestCase
{
    #[DataProvider('activationStatuses')]
    public function test_activation_status_maps_to_required_active_slot(ActivationStatus $status, ?int $slot): void
    {
        self::assertSame($slot, $status->activeSlot());
        self::assertSame($slot === 1, $status->isActive());
    }

    public static function activationStatuses(): array
    {
        return [
            [ActivationStatus::WaitingForAccount, 1],
            [ActivationStatus::Pending, 1],
            [ActivationStatus::AwaitingFailureReason, 1],
            [ActivationStatus::DispatchFailed, 1],
            [ActivationStatus::Activated, null],
            [ActivationStatus::Failed, null],
            [ActivationStatus::Cancelled, null],
        ];
    }

    #[DataProvider('promptStatuses')]
    public function test_failure_prompt_status_maps_to_database_lock_slot(FailurePromptStatus $status, ?int $slot): void
    {
        self::assertSame($slot, $status->activeSlot());
    }

    public static function promptStatuses(): array
    {
        return [
            [FailurePromptStatus::Sending, 1],
            [FailurePromptStatus::Ready, 1],
            [FailurePromptStatus::Consumed, null],
            [FailurePromptStatus::Closed, null],
            [FailurePromptStatus::Abandoned, null],
        ];
    }
}
