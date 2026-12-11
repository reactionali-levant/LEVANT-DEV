<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\Plans;

use App\Modules\Accounts\Models\CommercialPlan;
use Illuminate\Support\Carbon;

/**
 * Whether a plan is actually offerable for an operation — not just flagged
 * visible. A plan can be active and visible yet unpublishable because it has no
 * current price in the needed currency or no provider mapping for the
 * direction/region. This names each missing prerequisite rather than silently
 * dropping the plan from an offer.
 */
final readonly class CatalogIntegrityValidator
{
    public function __construct(
        private PlanPricingService $pricing,
        private CommercialCatalogQuery $catalog,
    ) {}

    /**
     * @return array{ok:bool,reasons:list<string>}
     */
    public function publishability(CommercialPlan $plan, string $direction, string $currency, string $region, ?string $accountConstraint = null, ?Carbon $at = null): array
    {
        $reasons = [];

        if (! $plan->isActive()) {
            $reasons[] = 'plan_not_active';
        }
        if (! $plan->isOfferableFor($direction)) {
            $reasons[] = 'plan_not_visible_for_direction';
        }
        if ($this->pricing->currentPrice($plan, $currency, $at) === null) {
            $reasons[] = 'no_current_price_in_currency';
        }
        $resolved = $this->catalog->resolveProviderMapping($plan, $direction, $region, $accountConstraint);
        if ($resolved['ambiguous']) {
            // Several SKUs remain eligible; a write must not guess which — the
            // plan is withheld until account/service-line context narrows it.
            $reasons[] = 'provider_mapping_ambiguous';
        } elseif ($resolved['mapping'] === null) {
            $reasons[] = 'no_provider_mapping';
        }

        return ['ok' => $reasons === [], 'reasons' => $reasons];
    }
}
