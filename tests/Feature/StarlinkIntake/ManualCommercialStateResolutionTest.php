<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\Accounts\Models\AccountProviderPlanReading;
use App\Modules\Accounts\Models\CommercialPlan;
use App\Modules\Accounts\Models\ProviderProduct;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\Plans\PlanCatalogService;
use App\Modules\Accounts\Services\Plans\PlanPricingService;
use App\Modules\Accounts\Services\Plans\PlanProviderMappingService;
use App\Modules\StarlinkIntake\Services\PlanChange\PlanChangeIntentResolver;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Console\GrantExplicitPermissionCommand;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The manual commercial workflow resolves the current plan from LEVANT's OWN
 * record (`commercial_plan_id`), not a provider reading — so an UNKNOWN
 * provider read does not block a valid stored plan, and a STALE reading of a
 * superseded plan does not make the next request treat the old plan as current.
 * The provider-state resolver stays separate for the automated execution guard.
 */
final class ManualCommercialStateResolutionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['accounts.dynamic_plans_enabled' => true]);
    }

    private function manager(): User
    {
        $user = User::factory()->create();
        app(PlatformPermissionService::class)->bootstrapGrant($user->fresh(), PlatformPermissionService::PLANS_MANAGE, new GrantExplicitPermissionCommand);

        return $user->fresh();
    }

    private function plan(User $actor, string $key): CommercialPlan
    {
        $plan = app(PlanCatalogService::class)->createPlan($actor, [
            'key' => $key, 'name_ar' => 'باقة '.$key, 'data_allowance_gb' => 100, 'visible_in_plan_change' => true,
        ]);
        app(PlanCatalogService::class)->activate($actor, $plan);
        app(PlanPricingService::class)->addPriceVersion($actor, $plan, ['currency' => 'USD', 'sell_price' => '65.00', 'cost' => '40.00']);

        return $plan->fresh();
    }

    private function resolver(): PlanChangeIntentResolver
    {
        return app(PlanChangeIntentResolver::class);
    }

    public function test_an_unknown_provider_reading_does_not_block_a_valid_stored_plan(): void
    {
        $actor = $this->manager();
        $b = $this->plan($actor, 'stored-b');
        $c = $this->plan($actor, 'target-c');
        $account = StarlinkAccount::createWithNumber(['account_number' => 'ACC-RES-1']);
        $account->forceFill(['commercial_plan_id' => $b->id])->saveQuietly();
        // An unknown provider reading (the product could not be recognised).
        (new AccountProviderPlanReading)->forceFill([
            'starlink_account_id' => $account->id, 'product_id' => null, 'observed_at' => now(),
        ])->save();
        $account = $account->fresh();

        // Provider-state resolver: unknown -> null (the old behaviour that blocked selection).
        $this->assertNull($this->resolver()->currentCommercialPlan($account));
        // Manual commercial-state resolver: the stored plan, unblocked.
        $this->assertSame($b->id, $this->resolver()->commercialStatePlan($account)?->id);
        // And a plan change is resolvable from it.
        $intent = $this->resolver()->resolve($account, $c->id);
        $this->assertSame([$b->id, $c->id], [$intent?->currentPlanId, $intent?->targetPlanId]);
    }

    public function test_after_a_change_a_stale_provider_reading_does_not_make_the_next_request_treat_the_old_plan_as_current(): void
    {
        $actor = $this->manager();
        $a = $this->plan($actor, 'old-a');
        $b = $this->plan($actor, 'new-b');
        $c = $this->plan($actor, 'next-c');
        // Account is NOW on B (an operator-confirmed A->B completion applied it).
        $account = StarlinkAccount::createWithNumber(['account_number' => 'ACC-RES-2']);
        $account->forceFill(['commercial_plan_id' => $b->id])->saveQuietly();

        // A STALE provider reading still shows A (the manual Starlink change has
        // not propagated to a sync yet). Map A's product so the provider-state
        // resolver recognises it.
        $product = ProviderProduct::create([
            'product_id' => 'us-old-a-0001', 'region_code' => 'US', 'currency' => 'USD',
            'product_type' => ProviderProduct::TYPE_SUBSCRIPTION_PLAN, 'is_unlimited' => false, 'data_allowance_gb' => 100,
        ]);
        $product->forceFill(['classified_by_user_id' => $actor->id, 'classified_at' => now()])->save();
        app(PlanProviderMappingService::class)->addMapping($actor, $a, $product->fresh(), ['direction' => 'both']);
        (new AccountProviderPlanReading)->forceFill([
            'starlink_account_id' => $account->id, 'product_id' => 'us-old-a-0001', 'observed_at' => now(),
        ])->save();
        $account = $account->fresh();

        // The provider-state resolver still reads the stale A (kept for the
        // automated guard); the manual resolver reads the operator-confirmed B.
        $this->assertSame($a->id, $this->resolver()->currentCommercialPlan($account)?->id);
        $this->assertSame($b->id, $this->resolver()->commercialStatePlan($account)?->id);

        // The next manual request therefore changes FROM B, not the stale A.
        $intent = $this->resolver()->resolve($account, $c->id);
        $this->assertSame([$b->id, $c->id], [$intent?->currentPlanId, $intent?->targetPlanId]);
    }
}
