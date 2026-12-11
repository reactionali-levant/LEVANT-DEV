<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\EntityBound;

use Illuminate\Contracts\Config\Repository as Config;

/**
 * The rollout switch for entity-bound sender intake.
 *
 * Off by default, and parsed as a boolean rather than trusted to PHP truthiness
 * — the string `"false"` is truthy, and a gate that opens because somebody
 * wrote the word is not a gate. The parsing happens once, in config, using the
 * same `filter_var(..., FILTER_VALIDATE_BOOL)` the activation workflow gate
 * uses.
 *
 * Two things this deliberately does **not** do.
 *
 * It does not outrank maintenance mode. Maintenance is checked first on every
 * Telegram update and stays that way; enabling this changes nothing about it.
 *
 * And it is not a readiness check. `enabled()` says an operator intends the new
 * flow; whether the *branch a request names* can be routed to is
 * `EntityBoundReadinessService::problemsForEntity()`, and whether *this* person
 * may file *this* request is RequestDestinationService. All three have to
 * agree, and each answers a different question.
 *
 * `EntityBoundReadinessService::report()` answers a fourth — whether the whole
 * estate is coherent — and deliberately gates nothing at runtime. It is the
 * pre-enable audit; one incomplete branch is not an outage for the rest.
 */
final readonly class EntityBoundIntakeGate
{
    public function __construct(private Config $config) {}

    public function enabled(): bool
    {
        return $this->config->get('starlink_intake.entity_bound.enabled') === true;
    }
}
