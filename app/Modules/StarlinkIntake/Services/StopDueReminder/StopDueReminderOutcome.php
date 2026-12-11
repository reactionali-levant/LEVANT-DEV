<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\StopDueReminder;

/**
 * What one pass over a reminder did, for the sweep's counters and for the
 * caller that sends the request card: the Operators a cycle was addressed to
 * are not sent the plain card as well.
 */
final readonly class StopDueReminderOutcome
{
    /** @param list<int> $operatorIds */
    public function __construct(
        public string $status,
        public array $operatorIds = [],
    ) {}
}
