<?php

declare(strict_types=1);

namespace App\Modules\Accounts\ValueObjects;

use App\Modules\Accounts\Models\CommercialPlan;
use App\Modules\Accounts\Models\StarlinkAccount;

/** Sensitive, read-only presentation. Call only after the viewer's money gate. */
final class AccountPlanSellPrice
{
    /** @return array{amount:string,currency:string}|null */
    public static function of(StarlinkAccount $account): ?array
    {
        $plan = $account->commercial_plan_id === null ? null : $account->commercialPlan;
        if ($plan === null || (int) $plan->id !== (int) $account->commercial_plan_id) {
            return null;
        }
        // Frozen agreements survive catalogue price expiry. Never select latest,
        // and never confuse a configuration's base price with its final quote.
        $quoted = $account->commercial_price_quote_id !== null;
        if (! $quoted && $plan->configuration_kind !== CommercialPlan::KIND_FIXED) {
            return null; // A configuration's base alone is never its final price.
        }
        $id = $quoted ? $account->commercial_price_quote_id : $account->commercial_plan_price_id;
        $price = $id === null ? null : ($quoted ? $account->commercialPriceQuote : $account->commercialPlanPrice);
        if ($price === null || (int) $price->id !== (int) $id || (int) $price->commercial_plan_id !== (int) $plan->id) {
            return null;
        }
        $minor = $quoted ? $price->final_sell_price_minor : $price->sell_price_minor;
        $exponent = $price->minor_unit_exponent;
        $currency = $price->currency;
        if (! is_int($minor) || $minor < 0 || ! is_int($exponent) || $exponent < 0 || $exponent > 6
            || ! is_string($currency) || ! preg_match('/^[A-Z]{3}$/D', $currency)) {
            return null;
        }

        return ['amount' => MinorUnits::toDecimal($minor, $exponent), 'currency' => $currency];
    }
}
