<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\Commands;

use App\Modules\StarlinkIntake\Services\EntityBound\DeviceIdentifierStep;
use App\Modules\StarlinkIntake\Services\IntakeValidator;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeMessageCatalog;

/**
 * «إيقاف مؤقت» — pause a device's service.
 *
 * The same two questions as the permanent stop, and a different request type.
 *
 * No routing, for the same reason: the account exists and already knows where
 * it belongs.
 *
 * The identical form is not a reason to merge the two. An operator working the
 * queue has to know whether they are ending a subscription or pausing one, and
 * so does everything downstream: the filters, the SLA, the history and whoever
 * reads the request a month later. A single type with a flag would put that
 * distinction somewhere only code can see.
 *
 * Filing this changes nothing about the account.
 */
final class DeviceTemporaryStopCommand implements CommandHandler
{
    use StopsADeviceForAReason;

    public const KEY = 'device_temporary_stop';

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
        return $this->messages->askTemporaryStopReason();
    }
}
