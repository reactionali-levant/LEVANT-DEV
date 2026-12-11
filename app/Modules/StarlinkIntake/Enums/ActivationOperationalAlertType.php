<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Enums;

enum ActivationOperationalAlertType: string
{
    case WaitingForAccount = 'waiting_for_account';
    case MissingDestinations = 'missing_destinations';
    case IncompleteData = 'incomplete_data';
    case ActivationDeliveryFailed = 'activation_delivery_failed';
    case BillingDeliveryFailed = 'billing_delivery_failed';
    case TelegramUncertain = 'telegram_uncertain';
    case ButtonCleanupFailed = 'button_cleanup_failed';
    case FailureDmFailed = 'failure_dm_failed';
    case InvalidRelationship = 'invalid_relationship';
    case PermissionDenied = 'permission_denied';
    case RecoveryRetryExhausted = 'recovery_retry_exhausted';
    case ImportConflictThreshold = 'import_conflict_threshold';
    case IntegrityCheckBlocker = 'integrity_check_blocker';
    case RolloutReadinessBlocker = 'rollout_readiness_blocker';

    /**
     * More than one account carries the same normalised serial. Raised by a
     * refused approval; the requester's reply promises the administration was
     * told, and this delivery is that promise being kept.
     */
    case SerialDuplicate = 'serial_duplicate';

    /**
     * «الايميل مستخدم» on a serial registered to that very account: the
     * attempt is held and only a person can resolve it
     * (`ActivationRolloverService`). Told to the operational-alert recipients
     * once per attempt — it went to the Classification's Operators until New
     * Activation stopped being Operator work (2026-10-17).
     */
    case KnownSerialHold = 'known_serial_hold';
}
