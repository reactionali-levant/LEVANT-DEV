<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\ProviderBilling;

/**
 * A business number and where it came from.
 *
 * The source travels with the number because the two are read together: `453`
 * off a LEVANT record is a fact, and `453` read out of a login is an inference
 * about a device nobody has filed yet. A reconciler comparing the ledger to an
 * invoice needs to know which one they are looking at, and a caller that
 * dropped the source would leave them unable to tell.
 */
final readonly class ResolvedAccountNumber
{
    private function __construct(
        public ?string $number,
        public string $source,
    ) {}

    public static function fromLevent(string $number): self
    {
        return new self($number, ProviderBillingAccountNumberResolver::SOURCE_LEVENT);
    }

    public static function fromLogin(string $number): self
    {
        return new self($number, ProviderBillingAccountNumberResolver::SOURCE_LOGIN);
    }

    public static function notFound(): self
    {
        return new self(null, ProviderBillingAccountNumberResolver::SOURCE_NOT_FOUND);
    }
}
