<?php

declare(strict_types=1);

namespace Tests\Unit\Accounts;

use App\Modules\Accounts\Models\CommercialPlan;
use App\Modules\Accounts\Models\CommercialPriceQuote;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\ValueObjects\AccountPlanPresentation;
use Tests\TestCase;

final class AccountPlanPresentationTest extends TestCase
{
    public function test_unlinked_legacy_and_unknown_values_keep_their_display(): void
    {
        $account = new StarlinkAccount;
        $account->forceFill(['package' => '100gb', 'financial_value_amount' => '130']);
        $this->assertSame('100 GB', AccountPlanPresentation::label($account));
        $this->assertNull(AccountPlanPresentation::plan($account));
        $account->package = 'unrecognized';
        $this->assertNull(AccountPlanPresentation::label($account));
    }

    public function test_missing_link_never_falls_back_to_stale_package(): void
    {
        $account = new StarlinkAccount;
        $account->forceFill(['commercial_plan_id' => 100, 'package' => 'unlimited']);
        $account->setRelation('commercialPlan', null);
        $this->assertNull(AccountPlanPresentation::label($account));
        $this->assertNull(AccountPlanPresentation::plan($account));
    }

    public function test_quote_label_requires_matching_plan_and_exposes_no_financial_fields(): void
    {
        $plan = new CommercialPlan;
        $plan->forceFill(['id' => 100, 'key' => 'priority', 'name_ar' => 'Priority']);
        $quote = new CommercialPriceQuote;
        $quote->forceFill(['commercial_plan_id' => 100, 'name_snapshot' => 'Priority 500GB', 'final_supplier_price_minor' => 12345]);
        $account = new StarlinkAccount;
        $account->forceFill(['commercial_plan_id' => 100, 'commercial_price_quote_id' => 200]);
        $account->setRelation('commercialPlan', $plan)->setRelation('commercialPriceQuote', $quote);
        $this->assertSame('Priority 500GB', AccountPlanPresentation::label($account));
        $this->assertSame(['id' => 100, 'key' => 'priority', 'name_ar' => 'Priority'], AccountPlanPresentation::plan($account));
        $quote->commercial_plan_id = 101;
        $this->assertNull(AccountPlanPresentation::label($account));
    }
}
