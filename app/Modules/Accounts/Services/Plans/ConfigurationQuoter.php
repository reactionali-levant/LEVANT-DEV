<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\Plans;

use App\Modules\Accounts\Models\CommercialBlockPrice;
use App\Modules\Accounts\Models\CommercialConfigurationPrice;
use App\Modules\Accounts\Models\CommercialPlan;
use App\Modules\Accounts\Models\CommercialPlanConfiguration;
use App\Modules\Accounts\Models\CommercialPriceQuote;
use App\Modules\Accounts\ValueObjects\MinorUnits;
use Illuminate\Support\Carbon;

/**
 * Prices a data-block configuration from LEVANT's own price versions, and
 * freezes a priced configuration into a quote. Read-only except `freeze()`.
 *
 * The two methods never meet in one figure (owner, 2026-10-30):
 *  - `fixed` plans: the configuration's own final price, or nothing;
 *  - `component` plans: base + Σ(quantity × unit price) — unless the
 *    configuration has its own fixed price, which then REPLACES the formula.
 *    It is never added to it.
 *
 * Every figure is an administrator-entered selling price in the requested
 * currency. A missing version, another currency or another exponent leaves the
 * configuration unpriced — nothing is converted, defaulted or borrowed from
 * the provider's reference prices. No tax is added: the final price is the
 * sum of the entered selling prices and nothing else.
 */
final readonly class ConfigurationQuoter
{
    public function __construct(private PlanPricingService $planPrices) {}

    /** @throws PlanCatalogException the reason it cannot be sold now */
    public function price(CommercialPlanConfiguration $configuration, string $currency, ?Carbon $at = null): PricedConfiguration
    {
        $at ??= Carbon::now();
        $plan = CommercialPlan::query()->findOrFail($configuration->commercial_plan_id);
        $quantities = $configuration->quantities();

        $violation = ConfigurationRules::violation($plan, $quantities);
        if ($violation !== null) {
            throw PlanCatalogException::code($violation);
        }

        $currency = strtoupper(trim($currency));
        if (preg_match('/^[A-Z]{3}$/', $currency) !== 1) {
            throw PlanCatalogException::code('price_currency_required');
        }
        $exponent = MinorUnits::exponentFor($currency);

        $fixed = $this->currentConfigurationPrice($configuration, $currency, $at);
        $method = $plan->pricing_method;

        if ($method === CommercialPlan::PRICING_FIXED || ($method === CommercialPlan::PRICING_COMPONENT && $fixed !== null)) {
            if ($fixed === null) {
                throw PlanCatalogException::code('configuration_unpriced');
            }
            $this->assertExponent($fixed->minor_unit_exponent, $exponent);

            return new PricedConfiguration(
                plan: $plan,
                configuration: $configuration,
                quantities: $quantities,
                currency: $currency,
                minorUnitExponent: $exponent,
                basis: CommercialPriceQuote::BASIS_FIXED_PRICE,
                configurationPriceId: $fixed->id,
                basePriceId: null,
                components: [],
                finalSellPriceMinor: $fixed->sell_price_minor,
            );
        }

        if ($method !== CommercialPlan::PRICING_COMPONENT) {
            throw PlanCatalogException::code('configuration_pricing_method_missing');
        }

        $base = $this->planPrices->currentPrice($plan, $currency, $at);
        if ($base === null) {
            throw PlanCatalogException::code('configuration_unpriced');
        }
        $this->assertExponent($base->minor_unit_exponent, $exponent);

        $components = [[
            'kind' => 'base',
            'block_size_gb' => null,
            'price_id' => $base->id,
            'unit_sell_price_minor' => $base->sell_price_minor,
            'quantity' => 1,
            'line_sell_price_minor' => $base->sell_price_minor,
        ]];
        $total = $base->sell_price_minor;

        foreach ($quantities->toArray() as $size => $count) {
            $unit = $this->currentBlockPrice($plan, $size, $currency, $at);
            if ($unit === null) {
                throw PlanCatalogException::code('configuration_unpriced');
            }
            $this->assertExponent($unit->minor_unit_exponent, $exponent);
            $line = $this->multiply($unit->unit_sell_price_minor, $count);
            $total = $this->add($total, $line);
            $components[] = [
                'kind' => 'block',
                'block_size_gb' => $size,
                'price_id' => $unit->id,
                'unit_sell_price_minor' => $unit->unit_sell_price_minor,
                'quantity' => $count,
                'line_sell_price_minor' => $line,
            ];
        }

        return new PricedConfiguration(
            plan: $plan,
            configuration: $configuration,
            quantities: $quantities,
            currency: $currency,
            minorUnitExponent: $exponent,
            basis: CommercialPriceQuote::BASIS_COMPONENT_FORMULA,
            configurationPriceId: null,
            basePriceId: $base->id,
            components: $components,
            finalSellPriceMinor: $total,
        );
    }

    /** Write the priced configuration as the request's immutable quote. */
    public function freeze(PricedConfiguration $priced, string $direction): CommercialPriceQuote
    {
        $quote = new CommercialPriceQuote;
        $quote->fill([
            'commercial_plan_id' => $priced->plan->id,
            'commercial_plan_configuration_id' => $priced->configuration->id,
            'direction' => $direction,
            'block_quantities' => $priced->quantities->toArray(),
            'total_data_gb' => $priced->quantities->totalDataGb(),
            'currency' => $priced->currency,
            'minor_unit_exponent' => $priced->minorUnitExponent,
            'pricing_basis' => $priced->basis,
            'configuration_price_id' => $priced->configurationPriceId,
            'base_price_id' => $priced->basePriceId,
            'components' => $priced->components,
            'final_sell_price_minor' => $priced->finalSellPriceMinor,
            'name_snapshot' => $priced->nameAr(),
        ]);
        $quote->save();

        return $quote;
    }

    public function currentBlockPrice(CommercialPlan $plan, int $sizeGb, string $currency, ?Carbon $at = null): ?CommercialBlockPrice
    {
        $at ??= Carbon::now();

        return CommercialBlockPrice::query()
            ->where('commercial_plan_id', $plan->id)
            ->where('block_size_gb', $sizeGb)
            ->where('currency', strtoupper($currency))
            ->where('effective_from', '<=', $at)
            ->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>', $at))
            ->orderByDesc('effective_from')
            ->first();
    }

    public function currentConfigurationPrice(CommercialPlanConfiguration $configuration, string $currency, ?Carbon $at = null): ?CommercialConfigurationPrice
    {
        $at ??= Carbon::now();

        return CommercialConfigurationPrice::query()
            ->where('commercial_plan_configuration_id', $configuration->id)
            ->where('currency', strtoupper($currency))
            ->where('effective_from', '<=', $at)
            ->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>', $at))
            ->orderByDesc('effective_from')
            ->first();
    }

    private function assertExponent(int $stored, int $expected): void
    {
        if ($stored !== $expected) {
            throw PlanCatalogException::code('configuration_price_currency_mismatch');
        }
    }

    /** Integer multiplication that refuses rather than overflowing into a float. */
    private function multiply(int $unit, int $count): int
    {
        if ($unit < 0 || $count < 0 || ($count > 0 && $unit > intdiv(PHP_INT_MAX, $count))) {
            throw PlanCatalogException::code('configuration_price_overflow');
        }

        return $unit * $count;
    }

    private function add(int $a, int $b): int
    {
        if ($a < 0 || $b < 0 || $a > PHP_INT_MAX - $b) {
            throw PlanCatalogException::code('configuration_price_overflow');
        }

        return $a + $b;
    }
}
