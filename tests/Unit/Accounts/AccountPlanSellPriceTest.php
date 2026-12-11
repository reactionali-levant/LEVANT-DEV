<?php

declare(strict_types=1);

namespace Tests\Unit\Accounts;

use App\Modules\Accounts\Models\CommercialPlan;
use App\Modules\Accounts\Models\CommercialPlanPrice;
use App\Modules\Accounts\Models\CommercialPriceQuote;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\ValueObjects\AccountPlanSellPrice;
use Tests\TestCase;

final class AccountPlanSellPriceTest extends TestCase
{
    private function account(): StarlinkAccount
    {
        $account = new StarlinkAccount;
        $account->forceFill(['commercial_plan_id' => 7, 'commercial_plan_price_id' => 8, 'financial_value_amount' => '130.00', 'financial_status' => 'مجاني']);
        $plan = new CommercialPlan;
        $plan->forceFill(['id' => 7, 'configuration_kind' => 'fixed']);
        $price = new CommercialPlanPrice;
        $price->forceFill(['id' => 8, 'commercial_plan_id' => 7, 'sell_price_minor' => 6500, 'currency' => 'USD', 'minor_unit_exponent' => 2, 'effective_to' => '2020-01-01']);

        return $account->setRelation('commercialPlan', $plan)->setRelation('commercialPlanPrice', $price);
    }

    public function test_frozen_linked_price_is_displayed_without_mutating_legacy_or_free_status(): void
    {
        $a = $this->account();
        $this->assertSame(['amount' => '65.00', 'currency' => 'USD'], AccountPlanSellPrice::of($a));
        $this->assertSame('130.00', $a->financial_value_amount);
        $this->assertSame('مجاني', $a->financial_status);
    }

    public function test_unknown_or_mismatched_links_never_fall_back_to_legacy_money(): void
    {
        foreach (['unlinked', 'missing_plan', 'missing_price', 'wrong_price_plan', 'wrong_price_id'] as $case) {
            $a = $this->account();
            match ($case) {
                'unlinked' => $a->commercial_plan_id = null,
                'missing_plan' => $a->setRelation('commercialPlan', null),
                'missing_price' => $a->setRelation('commercialPlanPrice', null),
                'wrong_price_plan' => $a->commercialPlanPrice->commercial_plan_id = 99,
                'wrong_price_id' => $a->commercialPlanPrice->id = 99,
            };
            $this->assertNull(AccountPlanSellPrice::of($a), $case);
        }
    }

    public function test_quote_uses_its_frozen_final_amount_not_the_base_price(): void
    {
        $a = $this->account();
        $a->commercial_price_quote_id = 9;
        $a->commercialPlan->configuration_kind = CommercialPlan::KIND_DATA_BLOCKS;
        $quote = new CommercialPriceQuote;
        $quote->forceFill(['id' => 9, 'commercial_plan_id' => 7, 'final_sell_price_minor' => 125000, 'currency' => 'KWD', 'minor_unit_exponent' => 3]);
        $a->setRelation('commercialPriceQuote', $quote);
        $this->assertSame(['amount' => '125.000', 'currency' => 'KWD'], AccountPlanSellPrice::of($a));
        $quote->commercial_plan_id = 99;
        $this->assertNull(AccountPlanSellPrice::of($a));
        $a->setRelation('commercialPriceQuote', null);
        $this->assertNull(AccountPlanSellPrice::of($a));
    }

    public function test_configuration_without_quote_never_displays_its_base_price_as_total(): void
    {
        $a = $this->account();
        $a->commercialPlan->configuration_kind = CommercialPlan::KIND_DATA_BLOCKS;
        $this->assertNull(AccountPlanSellPrice::of($a));
        $a->commercialPlan->configuration_kind = null;
        $this->assertNull(AccountPlanSellPrice::of($a));
        $a->commercialPlan->configuration_kind = CommercialPlan::KIND_FIXED;
        $this->assertSame(['amount' => '65.00', 'currency' => 'USD'], AccountPlanSellPrice::of($a));
    }

    public function test_zero_and_currency_exponents_are_not_unknown(): void
    {
        $a = $this->account();
        $a->commercialPlanPrice->forceFill(['sell_price_minor' => 0, 'currency' => 'JPY', 'minor_unit_exponent' => 0]);
        $this->assertSame(['amount' => '0', 'currency' => 'JPY'], AccountPlanSellPrice::of($a));
    }
}
