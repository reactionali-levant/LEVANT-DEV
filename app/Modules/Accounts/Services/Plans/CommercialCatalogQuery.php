<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\Plans;

use App\Modules\Accounts\Models\CommercialPlan;
use App\Modules\Accounts\Models\CommercialPlanProductMap;
use App\Modules\Accounts\Models\ProviderProduct;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Read-only queries over the commercial catalog, by operation direction.
 * Sender request surfaces and operations account context consume it; the
 * customer-facing request selection remains behind
 * `PLANS_DYNAMIC_CATALOG_ENABLED`.
 *
 * It never writes, never reaches Starlink, and never shows the provider's
 * reference price: an offer carries LEVANT's current selling price.
 */
final readonly class CommercialCatalogQuery
{
    /** The operation directions a consumer may query by. 'both' is a mapping attribute, not an operation. */
    private const QUERY_DIRECTIONS = [
        CommercialPlan::DIRECTION_PLAN_CHANGE,
        CommercialPlan::DIRECTION_NEW_ACTIVATION,
    ];

    public function __construct(
        private PlanPricingService $pricing,
        private ConfigurationQuoter $quoter,
    ) {}

    /**
     * Active plans visible for a direction (plan_change | new_activation), in
     * presentation order. Disabled, draft and archived plans are excluded.
     *
     * @return Collection<int,CommercialPlan>
     */
    public function plansForDirection(string $direction): Collection
    {
        $this->assertKnownDirection($direction);

        return CommercialPlan::query()
            ->active()
            ->where($direction === CommercialPlan::DIRECTION_NEW_ACTIVATION ? 'visible_in_new_activation' : 'visible_in_plan_change', true)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();
    }

    /**
     * The UNAMBIGUOUS provider mapping that serves a plan for a direction and
     * region — an account-specific mapping wins over the any-account one. Returns
     * null when none applies AND when more than one SKU remains eligible at the
     * winning precedence tier: a plan legitimately maps to several SKUs (e.g. an
     * old and a current one), and which to WRITE is not a guess this resolver may
     * make. Callers that must know why use `resolveProviderMapping()`.
     */
    public function providerMappingFor(CommercialPlan $plan, string $direction, string $region, ?string $accountConstraint = null): ?CommercialPlanProductMap
    {
        return $this->resolveProviderMapping($plan, $direction, $region, $accountConstraint)['mapping'];
    }

    /**
     * Resolve the provider mapping, naming the outcome: a single eligible
     * mapping, none, or an ambiguity that more account/service-line context must
     * settle before any execution. Never picks an arbitrary SKU.
     *
     * @return array{mapping:?CommercialPlanProductMap,ambiguous:bool}
     */
    public function resolveProviderMapping(CommercialPlan $plan, string $direction, string $region, ?string $accountConstraint = null): array
    {
        $this->assertKnownDirection($direction);

        // The account scope is normalised the SAME way the write path stores it,
        // so ' ACC-1' never misses a stored 'ACC-1' and silently falls back to the
        // any-account SKU.
        $accountConstraint = CommercialPlanProductMap::normalizeAccountConstraint($accountConstraint);

        $candidates = $plan->providerMappings()
            ->where('region_code', $region)
            ->with('product')
            ->get()
            ->filter(fn (CommercialPlanProductMap $m) => $m->servesDirection($direction)
                && ($m->account_constraint === null || $m->account_constraint === $accountConstraint)
                // Re-validated at RESOLVE time, not only at add time: a product
                // re-captured as a non-subscription (or Standby) since the mapping
                // was made must never be handed to a plan write.
                && $m->product !== null
                && $m->product->servesPlan($plan)
                && $m->product->region_code === $region);

        // An account-specific mapping is preferred over the any-account default;
        // resolve strictly within the winning tier, never across tiers.
        $specific = $candidates->filter(fn (CommercialPlanProductMap $m) => $m->account_constraint !== null);
        $tier = $specific->isNotEmpty()
            ? $specific
            : $candidates->filter(fn (CommercialPlanProductMap $m) => $m->account_constraint === null);

        // Ambiguity is over DISTINCT provider products: several rows that all
        // point at ONE SKU (e.g. a 'both' row and a 'plan_change' row) are not a
        // guess. Two different SKUs are, and the plan is withheld.
        if ($tier->pluck('provider_product_id')->unique()->count() > 1) {
            return ['mapping' => null, 'ambiguous' => true];
        }

        $mapping = $tier->first();
        if ($mapping === null) {
            return ['mapping' => null, 'ambiguous' => false];
        }

        // CROSS-PLAN precedence. Account-specific over any-account is decided over
        // ALL mappings of this product, not just this plan's — otherwise a global
        // mapping (product → plan A) and an account override (product → plan B for
        // this account) would BOTH be offered for that account, one provider
        // product resolving to two plans. The product resolves to exactly one plan
        // for this (region, direction, account); if that is another plan, this
        // plan's mapping is overridden and withheld; if it is genuinely split
        // across plans, it is ambiguous.
        $owner = $this->planOwningProduct($mapping->provider_product_id, $direction, $region, $accountConstraint);
        if ($owner['ambiguous']) {
            return ['mapping' => null, 'ambiguous' => true];
        }
        if ($owner['plan_id'] !== $plan->id) {
            return ['mapping' => null, 'ambiguous' => false];
        }

        return ['mapping' => $mapping, 'ambiguous' => false];
    }

    /**
     * The single commercial plan a provider product resolves to for a
     * (region, direction, account), applying account-specific-over-any-account
     * precedence across EVERY plan's mappings of that product. This is the
     * provider → one-plan contract the mapping table exists to keep.
     *
     * @return array{plan_id:?int,ambiguous:bool}
     */
    private function planOwningProduct(int $productId, string $direction, string $region, ?string $accountConstraint): array
    {
        $maps = CommercialPlanProductMap::query()
            ->where('provider_product_id', $productId)
            ->where('region_code', $region)
            ->get()
            ->filter(fn (CommercialPlanProductMap $m) => $m->servesDirection($direction)
                && ($m->account_constraint === null || $m->account_constraint === $accountConstraint));

        $specific = $maps->filter(fn (CommercialPlanProductMap $m) => $m->account_constraint !== null);
        $tier = $specific->isNotEmpty()
            ? $specific
            : $maps->filter(fn (CommercialPlanProductMap $m) => $m->account_constraint === null);

        $plans = $tier->pluck('commercial_plan_id')->unique();
        if ($plans->count() > 1) {
            return ['plan_id' => null, 'ambiguous' => true];
        }

        return ['plan_id' => $plans->first(), 'ambiguous' => false];
    }

    /**
     * Resolve an exact approved SKU to one plan; descriptions and allowances
     * grant nothing. A data-block base resolves only to a data-block plan and a
     * subscription only to a fixed one, so a Priority line is never read as
     * Roam 100 and the other way round.
     */
    public function planForProduct(string $productId, string $accountNumber): ?CommercialPlan
    {
        $products = ProviderProduct::query()->where('product_id', $productId)->get();
        $only = $products->count() === 1 ? $products->first() : null;
        if ($only === null || $only->is_standby || (! $only->isSubscriptionPlan() && ! $only->isDataBlockBase())) {
            return null;
        }
        $product = $products->first();
        $owners = [];
        foreach (self::QUERY_DIRECTIONS as $direction) {
            $owner = $this->planOwningProduct($product->id, $direction, $product->region_code, CommercialPlanProductMap::normalizeAccountConstraint($accountNumber));
            if ($owner['ambiguous']) {
                return null;
            }
            if ($owner['plan_id'] !== null) {
                $owners[] = (int) $owner['plan_id'];
            }
        }

        $plan = count(array_unique($owners)) === 1 ? CommercialPlan::query()->find($owners[0]) : null;

        return $plan !== null && $product->servesPlan($plan) ? $plan : null;
    }

    private function assertKnownDirection(string $direction): void
    {
        if (! in_array($direction, self::QUERY_DIRECTIONS, true)) {
            throw PlanCatalogException::code('unknown_direction');
        }
    }

    /**
     * The offer a consumer would show: every offerable plan that also has a
     * current selling price in `currency` AND a provider mapping for the
     * direction/region. This is an egress boundary, not an ORM convenience:
     * return allow-listed presentation fields so internal cost, tax, fees,
     * account constraints, and Starlink reference prices cannot reach a bot or
     * customer response by serializing a model.
     *
     * @return list<array{
     *     plan:array{id:int,key:string,name_ar:string,description:?string,data_allowance_gb:?int,is_unlimited:bool},
     *     price:array{id:int,currency:string,minor_unit_exponent:int,sell_price_minor:int,billing_cycle:string,effective_from:string},
     *     mapping:array{id:int,region_code:string,direction:string}
     * }>
     */
    public function offer(string $direction, string $currency, string $region, ?string $accountConstraint = null, ?Carbon $at = null): array
    {
        $offer = [];
        foreach ($this->fixedProductPlansFor($direction) as $plan) {
            $price = $this->pricing->currentPrice($plan, $currency, $at);
            $mapping = $this->providerMappingFor($plan, $direction, $region, $accountConstraint);
            if ($price !== null && $mapping !== null) {
                $offer[] = [
                    'plan' => [
                        'id' => $plan->id,
                        'key' => $plan->key,
                        'name_ar' => $plan->name_ar,
                        'description' => $plan->description,
                        'data_allowance_gb' => $plan->data_allowance_gb,
                        'is_unlimited' => $plan->is_unlimited,
                    ],
                    'price' => [
                        'id' => $price->id,
                        'currency' => $price->currency,
                        'minor_unit_exponent' => $price->minor_unit_exponent,
                        'sell_price_minor' => $price->sell_price_minor,
                        'billing_cycle' => $price->billing_cycle,
                        'effective_from' => $price->effective_from->toISOString(),
                    ],
                    'mapping' => [
                        'id' => $mapping->id,
                        'region_code' => $mapping->region_code,
                        'direction' => $mapping->direction,
                    ],
                ];
            }
        }

        return $offer;
    }

    /**
     * Request-time customer choices before a provider line/market is known.
     * New activations intentionally do not infer hardware eligibility from
     * another line's read. The employee verifies availability when fulfilling
     * the request. For plan changes, the extension performs that line-specific
     * check immediately before its write.
     *
     * A plan appears once even when it has mappings in several regions. Only
     * safe presentation fields and the current selling-price version leave the
     * catalog; provider IDs, costs, taxes, fees and reference prices stay in
     * the administrative/operations boundary.
     *
     * @return list<array{plan:array{id:int,key:string,name_ar:string,description:?string,data_allowance_gb:?int,is_unlimited:bool},price:array{id:int,currency:string,minor_unit_exponent:int,sell_price_minor:int,billing_cycle:string,effective_from:string}}>
     */
    public function customerOffersAnyRegion(string $direction, string $currency, ?string $accountConstraint = null, ?Carbon $at = null): array
    {
        $this->assertKnownDirection($direction);
        $offers = [];

        foreach ($this->fixedProductPlansFor($direction) as $plan) {
            $price = $this->pricing->currentPrice($plan, $currency, $at);
            if ($price === null) {
                continue;
            }

            // Fixed choices belong to LEVANT's manual commercial workflow,
            // not provider eligibility. Plan Change applies the frozen price on
            // «تم التغيير»; New Activation carries it through the supplier job
            // and applies it only when Billing confirms success. Neither needs
            // a provider SKU to be offered or filed. Automated provider writes
            // still re-validate their mappings and exact line eligibility at
            // execution claim time; this customer projection grants no write.

            $offers[] = [
                'plan' => [
                    'id' => $plan->id,
                    'key' => $plan->key,
                    'name_ar' => $plan->name_ar,
                    'description' => $plan->description,
                    'data_allowance_gb' => $plan->data_allowance_gb,
                    'is_unlimited' => $plan->is_unlimited,
                ],
                'price' => [
                    'id' => $price->id,
                    'currency' => $price->currency,
                    'minor_unit_exponent' => $price->minor_unit_exponent,
                    'sell_price_minor' => $price->sell_price_minor,
                    'billing_cycle' => $price->billing_cycle,
                    'effective_from' => $price->effective_from->toISOString(),
                ],
                'timing_options' => $this->timingOptions($plan, $direction),
            ];
        }

        return $offers;
    }

    /**
     * The published data-block configurations a requester may choose, each
     * priced NOW in `currency` from LEVANT's own price versions. A
     * configuration appears only when its plan is active and visible for the
     * direction, its base subscription resolves to one provider mapping, it is
     * published for the direction, today's block rules allow it, and every
     * price it needs exists in that currency — otherwise it is not for sale and
     * is silently absent, exactly like an unpriced fixed plan.
     *
     * Plan Change offers none while `PLANS_CONFIGURABLE_PLAN_CHANGE_ENABLED` is
     * off (owner, 2026-10-30): the provider write for a block configuration is
     * unproven, and a request nobody can execute is not offered.
     *
     * Egress, like `customerOffersAnyRegion()`: presentation fields, the final
     * price and its token only — never the components, costs, provider IDs or
     * the provider's reference prices.
     *
     * @return list<array{
     *     plan:array{id:int,key:string,name_ar:string,description:?string},
     *     configuration:array{id:int,name_ar:string,label:string,total_data_gb:int,blocks:list<array{block_size_gb:int,quantity:int}>},
     *     price:array{currency:string,minor_unit_exponent:int,sell_price_minor:int,pricing_token:string},
     *     timing_options:list<string>
     * }>
     */
    public function configurationOffersAnyRegion(string $direction, string $currency, ?string $accountConstraint = null, ?Carbon $at = null): array
    {
        return array_map(
            fn (PricedConfiguration $priced): array => $this->configurationOffer($priced, $direction),
            $this->pricedConfigurations($direction, $currency, $accountConstraint, $at),
        );
    }

    /**
     * One configuration offer, priced now — the filing's half of the offer
     * contract. Null when it is no longer for sale (unpublished, rules, a price
     * missing) or when `pricingToken` is not the price it carries now: a price
     * that moved since the requester saw it, or a forged one, is never filed.
     */
    public function pricedConfigurationOffer(int $planId, int $configurationId, string $pricingToken, string $direction, string $currency, ?string $accountConstraint = null): ?PricedConfiguration
    {
        foreach ($this->pricedConfigurations($direction, $currency, $accountConstraint) as $priced) {
            if ($priced->plan->id === $planId && $priced->configuration->id === $configurationId) {
                return hash_equals($priced->token(), $pricingToken) ? $priced : null;
            }
        }

        return null;
    }

    /** @return list<PricedConfiguration> */
    private function pricedConfigurations(string $direction, string $currency, ?string $accountConstraint, ?Carbon $at = null): array
    {
        $this->assertKnownDirection($direction);
        // The master dynamic-catalog switch still governs a plan-change
        // configuration offer; only the `configurable_plan_change_enabled`
        // AUTOMATION sub-gate is dropped, because a configuration change can now
        // be filed and completed by hand (the automated write stays refused at
        // the claim via `DynamicPlans::dataBlockWritesEnabled`).
        // The dynamic catalog is OFF by default, and that HIDES configuration
        // SELECTION across every surface at once: new activation, plan change,
        // the SPA and both Telegram commands all funnel through here, so a
        // configuration cannot be offered or re-quoted while it is hidden.
        // Existing accounts, quotes and their display are untouched, and
        // flipping the flag restores selection. (Widened from plan-change-only
        // so a new activation cannot select a configuration either — owner
        // 2026-11-07.)
        if (! DynamicPlans::enabled()) {
            return [];
        }

        $priced = [];
        foreach ($this->plansForDirection($direction)->filter(fn (CommercialPlan $plan): bool => $plan->hasDataBlocks()) as $plan) {
            // A PLAN CHANGE configuration is offered and
            // filable without a provider mapping — it is applied/executed by
            // hand, and the automated data-block WRITE stays gated at the claim
            // (`DynamicPlans::dataBlockWritesEnabled`). A NEW ACTIVATION still
            // needs a resolvable base SKU to be offered.
            if ($direction === CommercialPlan::DIRECTION_NEW_ACTIVATION
                && ! $this->resolvableInAnyRegion($plan, $direction, $accountConstraint)) {
                continue;
            }
            $configurations = $plan->configurations()
                ->where($direction === CommercialPlan::DIRECTION_NEW_ACTIVATION ? 'published_new_activation' : 'published_plan_change', true)
                ->orderBy('sort_order')
                ->orderBy('id')
                ->get();

            foreach ($configurations as $configuration) {
                try {
                    $priced[] = $this->quoter->price($configuration, $currency, $at);
                } catch (PlanCatalogException) {
                    continue;
                }
            }
        }

        return $priced;
    }

    /** @return array{plan:array<string,mixed>,configuration:array<string,mixed>,price:array<string,mixed>,timing_options:list<string>} */
    private function configurationOffer(PricedConfiguration $priced, string $direction): array
    {
        return [
            'plan' => [
                'id' => $priced->plan->id,
                'key' => $priced->plan->key,
                'name_ar' => $priced->plan->name_ar,
                'description' => $priced->plan->description,
            ],
            'configuration' => [
                'id' => $priced->configuration->id,
                'name_ar' => $priced->nameAr(),
                'label' => $priced->quantities->label(),
                'total_data_gb' => $priced->quantities->totalDataGb(),
                'blocks' => array_map(
                    static fn (int $size, int $count): array => ['block_size_gb' => $size, 'quantity' => $count],
                    array_keys($priced->quantities->toArray()),
                    array_values($priced->quantities->toArray()),
                ),
            ],
            'price' => [
                'currency' => $priced->currency,
                'minor_unit_exponent' => $priced->minorUnitExponent,
                'sell_price_minor' => $priced->finalSellPriceMinor,
                'pricing_token' => $priced->token(),
            ],
            'timing_options' => $this->timingOptions($priced->plan, $direction),
        ];
    }

    /** @return Collection<int,CommercialPlan> */
    private function fixedProductPlansFor(string $direction): Collection
    {
        return $this->plansForDirection($direction)->reject(fn (CommercialPlan $plan): bool => $plan->hasDataBlocks())->values();
    }

    /** @return list<string> */
    private function timingOptions(CommercialPlan $plan, string $direction): array
    {
        return $direction === CommercialPlan::DIRECTION_PLAN_CHANGE
            ? array_values(array_filter([
                $plan->plan_change_immediate_enabled ? 'immediate' : null,
                $plan->plan_change_next_cycle_enabled ? 'next_cycle' : null,
            ]))
            : [];
    }

    /** Does the plan's subscription resolve to exactly one provider mapping in some region? */
    private function resolvableInAnyRegion(CommercialPlan $plan, string $direction, ?string $accountConstraint): bool
    {
        $regions = $plan->providerMappings()
            ->with('product')
            ->get()
            ->filter(fn (CommercialPlanProductMap $mapping): bool => $mapping->servesDirection($direction)
                && ($mapping->account_constraint === null || $mapping->account_constraint === CommercialPlanProductMap::normalizeAccountConstraint($accountConstraint))
                && $mapping->product !== null
                && $mapping->product->servesPlan($plan)
                && $mapping->product->region_code === $mapping->region_code)
            ->pluck('region_code')->unique();

        return $regions->contains(fn (string $region): bool => $this->providerMappingFor($plan, $direction, $region, $accountConstraint) !== null);
    }
}
