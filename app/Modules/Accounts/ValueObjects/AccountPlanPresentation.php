<?php

declare(strict_types=1);

namespace App\Modules\Accounts\ValueObjects;

use App\Modules\Accounts\Models\StarlinkAccount;

/** Operational identity only: never serialize a plan's prices or provider mappings. */
final class AccountPlanPresentation
{
    public static function label(StarlinkAccount $account): ?string
    {
        if ($account->commercial_plan_id !== null) {
            $plan = $account->commercialPlan;
            if ($plan === null) {
                return null;
            }
            if ($account->commercial_price_quote_id !== null) {
                $quote = $account->commercialPriceQuote;

                return $quote !== null && (int) $quote->commercial_plan_id === (int) $plan->id
                    ? $quote->name_snapshot : null;
            }

            return $plan->name_ar;
        }

        return AccountPackage::isKnown($account->package) ? AccountPackage::label($account->package) : null;
    }

    /** @return array{id:int,key:string,name_ar:string}|null */
    public static function plan(StarlinkAccount $account): ?array
    {
        $plan = $account->commercial_plan_id === null ? null : $account->commercialPlan;

        return $plan === null ? null : ['id' => $plan->id, 'key' => $plan->key, 'name_ar' => $plan->name_ar];
    }
}
