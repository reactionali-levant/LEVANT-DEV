<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services;

use Illuminate\Contracts\Config\Repository as Config;

/**
 * How long an open request may wait before it counts as overdue.
 *
 * One definition for the SLA monitoring page and the operations dashboard, so
 * the two cannot report different overdue counts for the same queue.
 */
final readonly class IntakeSlaPolicy
{
    /**
     * This application's canonical answer for a type nobody has given an SLA:
     * the two stops, the reactivation and the plan change have no entry and
     * fall through to it.
     */
    public const DEFAULT_HOURS = 24;

    public function __construct(private Config $config) {}

    /** @return array<string,int> */
    public function configured(): array
    {
        $configured = (array) $this->config->get('starlink_intake.sla_hours', []);

        return [
            'new_activation' => max(1, (int) ($configured['new_activation'] ?? self::DEFAULT_HOURS)),
            'fault' => max(1, (int) ($configured['fault'] ?? 12)),
            'password_change' => max(1, (int) ($configured['password_change'] ?? 8)),
            // The stops, the reactivation and the plan change are deliberately
            // absent. A type with no entry falls through `hoursFor()`'s
            // default, which is this application's canonical answer for
            // "nobody has decided yet". Inventing per-type numbers here would
            // have made operational decisions in a code change.
        ];
    }

    public function hoursFor(string $command): int
    {
        return $this->configured()[$command] ?? self::DEFAULT_HOURS;
    }
}
