<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Exceptions;

use RuntimeException;

/**
 * A supplier task was refused, with nothing written.
 *
 * `codeName` is the API code the page branches on (`permission_denied`,
 * `account_not_matched`, `supplier_task_exists`,
 * `supplier_destination_missing`, `validation_error`); `reason` is the precise
 * refusal, for the audit row only — `account_not_matched` deliberately covers
 * an unknown device and one outside the Operator's Classifications alike.
 */
final class SupplierTaskRefused extends RuntimeException
{
    public function __construct(public readonly string $codeName, public readonly string $reason)
    {
        parent::__construct($codeName);
    }
}
