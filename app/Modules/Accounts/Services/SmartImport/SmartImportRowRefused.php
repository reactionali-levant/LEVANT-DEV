<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\SmartImport;

use RuntimeException;

/**
 * One row the domain refused, rolled back to its own savepoint.
 *
 * Distinct from an unexpected `Throwable` for the same reason `blocked` and
 * `failed` are separate counts: this is the system working. An activated
 * account cannot be handed back to the allocation inventory by a spreadsheet,
 * and saying so is the correct outcome — reporting it as a failure would put a
 * business rule in the same bucket as a database error and send somebody
 * looking for a bug.
 *
 * Thrown rather than returned so the row's savepoint unwinds. A refusal that
 * left the other columns written would be a partial application of a row the
 * operator was told was refused.
 */
final class SmartImportRowRefused extends RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct($reason);
    }
}
