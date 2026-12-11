<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\Plans;

use Illuminate\Support\Carbon;

/** Validates an offer at the final request write and freezes its customer price. */
final readonly class CustomerPlanSelection
{
    public function __construct(
        private CommercialCatalogQuery $catalog,
        private ConfigurationQuoter $quoter,
    ) {}

    /**
     * @return array{plan_id:int,plan_key:string,plan_name_ar:string,price_id:int,currency:string,minor_unit_exponent:int,sell_price_minor:int,billing_cycle:string,selected_at:string,plan_change_timing?:string}|null
     */
    public function snapshot(int $planId, int $priceId, string $direction, string $currency, ?string $accountConstraint = null, ?string $timing = null): ?array
    {
        foreach ($this->catalog->customerOffersAnyRegion($direction, $currency, $accountConstraint) as $offer) {
            if ($offer['plan']['id'] !== $planId || $offer['price']['id'] !== $priceId) {
                continue;
            }

            if ($direction === 'plan_change' && ! in_array($timing, $offer['timing_options'], true)) {
                return null;
            }
            if ($direction !== 'plan_change' && $timing !== null) {
                return null;
            }

            return [
                'plan_id' => $planId,
                'plan_key' => $offer['plan']['key'],
                'plan_name_ar' => $offer['plan']['name_ar'],
                'price_id' => $priceId,
                'currency' => $offer['price']['currency'],
                'minor_unit_exponent' => $offer['price']['minor_unit_exponent'],
                'sell_price_minor' => $offer['price']['sell_price_minor'],
                'billing_cycle' => $offer['price']['billing_cycle'],
                'selected_at' => Carbon::now()->toISOString(),
                ...($direction === 'plan_change' ? ['plan_change_timing' => $timing] : []),
            ];
        }

        return null;
    }

    /**
     * The data-block counterpart of `snapshot()`: a published configuration,
     * priced now, accepted only when `pricingToken` is the price it carries now.
     *
     * The shape is a superset of the fixed one so every surface that renders a
     * selection (`plan_name_ar`, `sell_price_minor`, `currency`) renders this
     * one unchanged: `plan_name_ar` is the configuration's full name and
     * `sell_price_minor` its FINAL price. `price_id` is null — there is no one
     * price version — and `configuration_id` marks the shape; the quote that
     * freezes it is written by `freezeConfiguration()` at the filing.
     *
     * @return array<string,mixed>|null
     */
    public function configurationSnapshot(int $planId, int $configurationId, string $pricingToken, string $direction, string $currency, ?string $accountConstraint = null, ?string $timing = null): ?array
    {
        $priced = $this->catalog->pricedConfigurationOffer($planId, $configurationId, $pricingToken, $direction, $currency, $accountConstraint);
        if ($priced === null) {
            return null;
        }
        $timingOptions = $direction === 'plan_change'
            ? array_values(array_filter([
                $priced->plan->plan_change_immediate_enabled ? 'immediate' : null,
                $priced->plan->plan_change_next_cycle_enabled ? 'next_cycle' : null,
            ]))
            : [];
        if ($direction === 'plan_change' && ! in_array($timing, $timingOptions, true)) {
            return null;
        }
        if ($direction !== 'plan_change' && $timing !== null) {
            return null;
        }

        return [
            'plan_id' => $priced->plan->id,
            'plan_key' => $priced->plan->key,
            'plan_name_ar' => $priced->nameAr(),
            'price_id' => null,
            'configuration_id' => $priced->configuration->id,
            'configuration_label' => $priced->quantities->label(),
            'block_quantities' => $priced->quantities->toArray(),
            'total_data_gb' => $priced->quantities->totalDataGb(),
            'pricing_basis' => $priced->basis,
            'pricing_token' => $priced->token(),
            'currency' => $priced->currency,
            'minor_unit_exponent' => $priced->minorUnitExponent,
            'sell_price_minor' => $priced->finalSellPriceMinor,
            'selected_at' => Carbon::now()->toISOString(),
            ...($direction === 'plan_change' ? ['plan_change_timing' => $timing] : []),
        ];
    }

    /** Is this stored selection a data-block configuration (rather than a fixed plan)? */
    public static function isConfiguration(mixed $selection): bool
    {
        return is_array($selection) && ($selection['configuration_id'] ?? null) !== null;
    }

    /**
     * Freeze a configuration selection into its quote, inside the transaction
     * that files the request. The selection is priced AGAIN here and must
     * still carry the same token and final price; otherwise null and nothing is
     * written — a price that moved between the requester's choice and the
     * filing is refused, never silently swapped.
     *
     * @param  array<string,mixed>  $selection  from `configurationSnapshot()`
     * @return array<string,mixed>|null the selection with its `quote_id`
     */
    public function freezeConfiguration(array $selection, string $direction, string $currency, ?string $accountConstraint = null): ?array
    {
        $planId = filter_var($selection['plan_id'] ?? null, FILTER_VALIDATE_INT);
        $configurationId = filter_var($selection['configuration_id'] ?? null, FILTER_VALIDATE_INT);
        $token = $selection['pricing_token'] ?? null;
        if ($planId === false || $configurationId === false || ! is_string($token)) {
            return null;
        }

        $priced = $this->catalog->pricedConfigurationOffer((int) $planId, (int) $configurationId, $token, $direction, $currency, $accountConstraint);
        if ($priced === null || $priced->finalSellPriceMinor !== ($selection['sell_price_minor'] ?? null)
            || $priced->currency !== ($selection['currency'] ?? null)) {
            return null;
        }

        return [...$selection, 'quote_id' => $this->quoter->freeze($priced, $direction)->id];
    }
}
