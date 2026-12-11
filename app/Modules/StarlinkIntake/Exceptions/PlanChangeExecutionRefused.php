<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Exceptions;

use RuntimeException;

/**
 * A «تغيير الباقة» execution was refused, with nothing written — so the
 * Extension sends nothing to Starlink.
 *
 * `codeName` is the API code (`plan_change_not_claimable`,
 * `plan_change_execution_exists`, `plan_change_execution_not_found`,
 * `state_conflict`); `reason` is the precise refusal — for the audit row, and
 * for `plan_change_execution_exists` also the hold the Extension words its
 * answer from (`in_progress`, `unresolved`, `verified`).
 */
final class PlanChangeExecutionRefused extends RuntimeException
{
    public function __construct(public readonly string $codeName, public readonly string $reason)
    {
        parent::__construct($codeName);
    }
}
