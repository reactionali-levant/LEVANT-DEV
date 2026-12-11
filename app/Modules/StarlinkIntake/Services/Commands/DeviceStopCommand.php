<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\Commands;

use App\Modules\StarlinkIntake\Services\EntityBound\DeviceIdentifierStep;
use App\Modules\StarlinkIntake\Services\IntakeValidator;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeMessageCatalog;

/**
 * «إيقاف الجهاز» — stop a device's service.
 *
 * The account number and why. Both questions and the whole flow live in
 * `StopsADeviceForAReason`; this class exists to name the type and the one
 * sentence that differs from the temporary stop.
 *
 * No routing: the account already exists and its row holds the Classification,
 * Entity and Distribution Place. The number is the destination selector.
 *
 * Filing this changes nothing about the account. It creates a request an
 * operator then processes through the existing workflow — no allocation
 * status, no service status, no billing field is touched here.
 */
final class DeviceStopCommand implements CommandHandler
{
    use StopsADeviceForAReason;

    public const KEY = 'device_stop';

    public function __construct(
        private readonly IntakeValidator $validator,
        private readonly IntakeMessageCatalog $messages,
        private readonly DeviceIdentifierStep $identifierStep,
    ) {}

    public function key(): string
    {
        return self::KEY;
    }

    protected function askReasonPrompt(): string
    {
        return $this->messages->askStopReason();
    }
}
