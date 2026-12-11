<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\Plans;

use App\Modules\Accounts\Models\CommercialPlan;
use App\Modules\Accounts\Models\CommercialPlanConfiguration;
use App\Modules\Accounts\ValueObjects\BlockQuantities;

/**
 * A configuration priced at one instant in one currency: which method priced
 * it, every price version it used with its unit amount, and the final selling
 * price. Computed, not stored — `ConfigurationQuoter::freeze()` writes it into
 * a `CommercialPriceQuote` when a request is filed.
 *
 * `token()` fingerprints exactly the versions and amounts the requester was
 * shown. A client returns it with its choice; the filing recomputes and refuses
 * a different token, so a price that moved in between — or a forged one — is
 * never filed.
 */
final readonly class PricedConfiguration
{
    /**
     * @param  list<array{kind:string,block_size_gb:?int,price_id:int,unit_sell_price_minor:int,quantity:int,line_sell_price_minor:int}>  $components
     */
    public function __construct(
        public CommercialPlan $plan,
        public CommercialPlanConfiguration $configuration,
        public BlockQuantities $quantities,
        public string $currency,
        public int $minorUnitExponent,
        public string $basis,
        public ?int $configurationPriceId,
        public ?int $basePriceId,
        public array $components,
        public int $finalSellPriceMinor,
    ) {}

    /**
     * "Local Priority — 2×50GB + 1×500GB": the name every surface freezes.
     * Capped at the activation job's 120-character name snapshot, so the quote
     * and the job store the same spelling and the approval can compare them.
     */
    public function nameAr(): string
    {
        return mb_substr($this->plan->name_ar.' — '.$this->quantities->label(), 0, 120);
    }

    public function token(): string
    {
        return hash('sha256', (string) json_encode([
            'configuration_id' => $this->configuration->id,
            'quantities' => $this->quantities->key(),
            'currency' => $this->currency,
            'exponent' => $this->minorUnitExponent,
            'basis' => $this->basis,
            'configuration_price_id' => $this->configurationPriceId,
            'base_price_id' => $this->basePriceId,
            'components' => $this->components,
            'final' => $this->finalSellPriceMinor,
        ]));
    }
}
