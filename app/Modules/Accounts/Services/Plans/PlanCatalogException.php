<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\Plans;

use RuntimeException;

/**
 * A known, named failure in the commercial-plan domain. The message is a
 * machine code (`plan_forbidden`, `plan_key_taken`, `price_overlap`, …); the
 * central handler maps it, and tests assert on it.
 */
final class PlanCatalogException extends RuntimeException
{
    public static function forbidden(): self
    {
        return new self('plan_forbidden');
    }

    public static function code(string $code): self
    {
        return new self($code);
    }
}
