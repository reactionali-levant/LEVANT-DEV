<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Exceptions;

use RuntimeException;

/**
 * The under-lock re-check in `HermesOperatorCommand::provision()` found the user
 * or operator state had moved during the confirmation prompt (an admin linked a
 * chat, reset the password, promoted the user, or the row vanished), so the
 * transaction must roll back and the refusal be recorded.
 *
 * It carries the specific refusal reason so the caller audits it precisely. It
 * is deliberately NOT a bare RuntimeException: a real database failure on the
 * insert is a PDOException (itself a RuntimeException) and must bubble to the
 * framework handler, never be mislabelled "state changed, try again".
 */
final class HermesProvisionAborted extends RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct('hermes_provision_aborted:'.$reason);
    }
}
