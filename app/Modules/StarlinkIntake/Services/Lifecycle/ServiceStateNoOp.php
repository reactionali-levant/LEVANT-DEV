<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\Lifecycle;

use App\Modules\Accounts\Enums\ServiceStatus;
use App\Modules\Accounts\Models\StarlinkAccount;

/**
 * A request that would leave its device exactly as it is.
 *
 * A temporary stop for a device already «إيقاف مؤقت», or a reactivation for one
 * already «فعال», was filed, approved and worked like any other — an Operator
 * then «did» nothing. The owner ruled that it is refused instead, with the
 * device's state named (2026-10-16).
 *
 * ## The target is the completion's, not a second table
 *
 * What a request leaves its account at is `RequestLifecycleEffect`, the one
 * rule completing a request writes. Asking it here means a type added there is
 * judged here without being named, and the two can never disagree about what
 * a type does.
 *
 * ## «إيقاف الجهاز» is never refused
 *
 * It ENDS a device's service, a temporary stop pauses it, and both leave the
 * account «إيقاف مؤقت» — the estate has no word for ended. So a device that
 * reads «إيقاف مؤقت» may be paused and about to be ended, which is real work.
 * The state cannot prove that ending it changes nothing, and a guard that
 * refuses real work is worse than none.
 *
 * ## Only a state it can read
 *
 * The device's current state is `service_status`, which Provider Sync keeps
 * to Starlink's reading (DECISIONS: Starlink is authoritative when a sync
 * happens). A status that is not one of the approved words, or no account,
 * proves nothing either way, so nothing is refused for it.
 */
final class ServiceStateNoOp
{
    /** The state the device already holds, when this request would change nothing; null otherwise. */
    public static function alreadyIn(string $command, ?StarlinkAccount $account): ?ServiceStatus
    {
        $effect = RequestLifecycleEffect::forCommand($command);
        if ($effect === null || $account === null || $effect->operation === RequestLifecycleEffect::OPERATION_STOP) {
            return null;
        }

        return ServiceStatus::match($account->service_status) === $effect->serviceStatus
            ? $effect->serviceStatus
            : null;
    }
}
