<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\Plans;

use App\Modules\Accounts\Models\CommercialBlockPrice;
use App\Modules\Accounts\Models\CommercialConfigurationPrice;
use App\Modules\Accounts\Models\CommercialPlan;
use App\Modules\Accounts\Models\CommercialPlanBlockRule;
use App\Modules\Accounts\Models\CommercialPlanConfiguration;

/**
 * The plan-administration view of a `data_blocks` plan: its rules, its block
 * and configuration price versions, and each configuration as it would sell
 * NOW in USD — the final price and how it was reached, or the reason it is not
 * for sale. For the protected admin surface only (`starlink-plans.manage`);
 * the requester offers are `CommercialCatalogQuery`'s and carry none of this.
 */
final readonly class DataBlockPlanAdminView
{
    /** The currency every request surface offers in (owner, 2026-10-28). */
    private const PREVIEW_CURRENCY = 'USD';

    public function __construct(private ConfigurationQuoter $quoter) {}

    /** @return array<string,mixed> */
    public function of(CommercialPlan $plan): array
    {
        if (! $plan->hasDataBlocks()) {
            return [];
        }

        return [
            'pricing_method' => $plan->pricing_method,
            'min_total_blocks' => $plan->min_total_blocks,
            'block_rules' => $plan->blockRules()->orderBy('block_size_gb')->get()
                ->map(fn (CommercialPlanBlockRule $rule): array => $this->rule($rule))->values()->all(),
            'block_prices' => $plan->blockPrices()->orderBy('block_size_gb')->orderByDesc('effective_from')->get()
                ->map(fn (CommercialBlockPrice $price): array => [
                    'id' => $price->id, 'block_size_gb' => $price->block_size_gb, 'currency' => $price->currency,
                    'minor_unit_exponent' => $price->minor_unit_exponent, 'unit_sell_price_minor' => $price->unit_sell_price_minor,
                    'effective_from' => $price->effective_from?->toISOString(), 'effective_to' => $price->effective_to?->toISOString(),
                ])->values()->all(),
            'configurations' => $plan->configurations()->orderBy('sort_order')->orderBy('id')->get()
                ->map(fn (CommercialPlanConfiguration $configuration): array => $this->configuration($configuration))->values()->all(),
        ];
    }

    /** @return array<string,mixed> */
    public function configuration(CommercialPlanConfiguration $configuration): array
    {
        $quantities = $configuration->quantities();
        try {
            $priced = $this->quoter->price($configuration, self::PREVIEW_CURRENCY);
            $preview = [
                'currency' => $priced->currency,
                'minor_unit_exponent' => $priced->minorUnitExponent,
                'sell_price_minor' => $priced->finalSellPriceMinor,
                'pricing_basis' => $priced->basis,
                'components' => $priced->components,
                'unavailable_reason' => null,
            ];
        } catch (PlanCatalogException $refused) {
            $preview = ['unavailable_reason' => $refused->getMessage()];
        }

        return [
            'id' => $configuration->id,
            'blocks_key' => $configuration->blocks_key,
            'label' => $quantities->label(),
            'total_data_gb' => $configuration->total_data_gb,
            'blocks' => array_map(
                static fn (int $size, int $count): array => ['block_size_gb' => $size, 'quantity' => $count],
                array_keys($quantities->toArray()),
                array_values($quantities->toArray()),
            ),
            'published_new_activation' => $configuration->published_new_activation,
            'published_plan_change' => $configuration->published_plan_change,
            'sort_order' => $configuration->sort_order,
            'fixed_prices' => $configuration->prices()->orderByDesc('effective_from')->get()
                ->map(fn (CommercialConfigurationPrice $price): array => [
                    'id' => $price->id, 'currency' => $price->currency, 'minor_unit_exponent' => $price->minor_unit_exponent,
                    'sell_price_minor' => $price->sell_price_minor,
                    'effective_from' => $price->effective_from?->toISOString(), 'effective_to' => $price->effective_to?->toISOString(),
                ])->values()->all(),
            'usd_preview' => $preview,
        ];
    }

    /** @return array<string,mixed> */
    public function rule(CommercialPlanBlockRule $rule): array
    {
        return [
            'id' => $rule->id,
            'block_size_gb' => $rule->block_size_gb,
            'min_quantity' => $rule->min_quantity,
            'max_quantity' => $rule->max_quantity,
            'provider_product_id' => $rule->provider_product_id,
        ];
    }
}
