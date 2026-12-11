<?php

declare(strict_types=1);

namespace App\Modules\ExcelLab\Services\Workbook;

use InvalidArgumentException;

/**
 * Thrown by WritePlan::assertWellFormed when a plan rehydrated at a
 * trust boundary (disk JSON) violates the structural contract.
 *
 * The `reason` is a stable machine-readable code (e.g. `unknown_mode`,
 * `numeric_value_not_numeric`) safe to log and audit. Never carries
 * row contents.
 */
final class WritePlanInvalidException extends InvalidArgumentException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct($reason);
    }
}
