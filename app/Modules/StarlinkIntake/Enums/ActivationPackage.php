<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Enums;

enum ActivationPackage: string
{
    case OneHundredGb = '100gb';
    case Unlimited = 'unlimited';
    /** The request carries a verified commercial-plan price snapshot. */
    case Commercial = 'commercial';

    /**
     * Whether this package contradicts the request it would approve: a
     * request filed with a commercial selection takes `commercial` and nothing
     * else, and only such a request may (2026-10-31 review). The one rule for
     * every approval path, the activation workflow's and the legacy one.
     */
    public function contradicts(mixed $payload): bool
    {
        $hasSelection = is_array($payload) && is_array($payload['commercial_selection'] ?? null);

        return $hasSelection !== ($this === self::Commercial);
    }
}
