<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\Lifecycle;

use App\Modules\Accounts\Enums\ServiceStatus;

/**
 * What completing a request does to the account it names.
 *
 * A pure lookup: no database, no Telegram, no clock. The rule is small enough
 * to read in one screen, and putting it here rather than inline in the callback
 * handler is what stops the Telegram path and the web path from reaching
 * different conclusions about the same request type.
 *
 * ## Stop and temporary stop converge, and stay distinct
 *
 * Both suspend the service, because that is the only honest thing the account
 * can say: the dish is off. The difference between "stopped" and "stopped for
 * now" is real, but it is a fact about the REQUEST — its type, its history,
 * what the customer was told — not a second suspended state the estate has a
 * word for. So `serviceStatus` is the same for both and `operation` is not:
 * Data Entry and the workspace need to tell them apart, and they read the
 * operation rather than guessing from the status.
 *
 * ## Null is a real answer
 *
 * A fault or a password change completing must not touch `service_status` at
 * all, and `new` is deliberately absent too: new activation already writes the
 * account through `ActivationWorkflowService::applyActivation()`, and a second
 * writer for one transition is how two paths start disagreeing about it.
 *
 * An unrecognised command answers null rather than falling through to a
 * default, so a request type added later writes nothing to an account until
 * somebody decides here what it should write.
 */
final readonly class RequestLifecycleEffect
{
    public const OPERATION_STOP = 'device_stop';

    public const OPERATION_TEMPORARY_STOP = 'device_temporary_stop';

    public const OPERATION_REACTIVATION = 'stopped_device_reactivation';

    private function __construct(
        /** The status the account ends up at. */
        public ServiceStatus $serviceStatus,
        /**
         * Which operation this was, recorded explicitly.
         *
         * Stored on the Data Entry task so the web UI and the Telegram message
         * never infer the operation from display text.
         */
        public string $operation,
    ) {}

    /**
     * The effect for a stored `intake_submissions.command`, or null when the
     * type has no account effect.
     *
     * The keys are `CommandHandler::key()` values — `device_stop`,
     * `device_temporary_stop`, `stopped_device_reactivation` — because that is
     * what every submission writer stores (`StopsADeviceForAReason` and the
     * reactivation command both persist `'command' => $this->key()`). This
     * table originally matched the ASCII slash aliases from
     * `PublicRequestTypes::TYPES[...]['command']` (`stop`, `tempstop`,
     * `reactivate`), which no submission row ever carries — so the whole
     * completion lifecycle silently never fired.
     * `RequestLifecycleEffectKeysTest` pins the vocabulary to the registry.
     */
    public static function forCommand(string $command): ?self
    {
        return match ($command) {
            self::OPERATION_STOP => new self(ServiceStatus::Suspended, self::OPERATION_STOP),
            self::OPERATION_TEMPORARY_STOP => new self(ServiceStatus::Suspended, self::OPERATION_TEMPORARY_STOP),
            self::OPERATION_REACTIVATION => new self(ServiceStatus::Active, self::OPERATION_REACTIVATION),
            default => null,
        };
    }

    /** Does completing this request type write anything to an account? */
    public static function touchesAccount(string $command): bool
    {
        return self::forCommand($command) !== null;
    }
}
