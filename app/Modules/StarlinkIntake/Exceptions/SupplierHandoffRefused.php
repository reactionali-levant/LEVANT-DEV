<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Exceptions;

use RuntimeException;

/**
 * A supplier handoff was refused, with nothing written.
 *
 * `code` is the API code the page branches on (`request_not_found`,
 * `state_conflict`, `stale_action`, `supplier_destination_missing`,
 * `validation_error`); `reason` is the precise refusal, for the audit row.
 */
final class SupplierHandoffRefused extends RuntimeException
{
    public function __construct(public readonly string $codeName, public readonly string $reason)
    {
        parent::__construct($codeName);
    }
}
