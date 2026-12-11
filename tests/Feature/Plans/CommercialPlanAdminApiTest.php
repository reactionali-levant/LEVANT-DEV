<?php

declare(strict_types=1);

namespace Tests\Feature\Plans;

use App\Models\User;
use App\Modules\Accounts\Models\CommercialPlan;
use App\Modules\Accounts\Models\ProviderProduct;
use App\Platform\Auth\Models\UserTwoFactor;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Console\GrantExplicitPermissionCommand;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class CommercialPlanAdminApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_current_single_permission_gates_reads_and_writes(): void
    {
        $unauthorised = User::factory()->create();
        $this->authenticate($unauthorised)
            ->getJson('/api/accounts/commercial-plans', ['Referer' => 'http://localhost'])
            ->assertForbidden()->assertJsonPath('code', 'plan_forbidden');

        $this->authenticate($unauthorised)
            ->postJson('/api/accounts/commercial-plans', ['key' => 'roam-100', 'name_ar' => 'تجوال 100'], ['Referer' => 'http://localhost'])
            ->assertForbidden()->assertJsonPath('code', 'plan_forbidden');

        $captured = ProviderProduct::query()->create([
            'product_id' => 'gr-unreviewed-0526', 'region_code' => 'GR', 'product_type' => ProviderProduct::TYPE_UNKNOWN,
        ]);
        $this->authenticate($unauthorised)
            ->postJson("/api/accounts/provider-products/{$captured->id}/classification", ['product_type' => ProviderProduct::TYPE_ACCESS_FEE], ['Referer' => 'http://localhost'])
            ->assertForbidden()->assertJsonPath('code', 'plan_forbidden');

        app(PlatformPermissionService::class)->bootstrapGrant(
            $unauthorised->fresh(), PlatformPermissionService::PLANS_MANAGE, new GrantExplicitPermissionCommand,
        );

        $this->authenticate($unauthorised->fresh())
            ->getJson('/api/accounts/commercial-plans', ['Referer' => 'http://localhost'])
            ->assertOk()->assertJsonPath('plans', []);

        $this->authenticate($unauthorised->fresh())
            ->postJson('/api/accounts/commercial-plans', [
                'key' => 'roam-100', 'name_ar' => 'تجوال 100', 'data_allowance_gb' => 100,
                'visible_in_new_activation' => true,
            ], ['Referer' => 'http://localhost'])
            ->assertCreated()->assertJsonPath('plan.status', 'draft');
    }

    public function test_authorised_read_returns_internal_pricing_only_on_the_protected_admin_surface(): void
    {
        $actor = User::factory()->create();
        app(PlatformPermissionService::class)->bootstrapGrant(
            $actor, PlatformPermissionService::PLANS_MANAGE, new GrantExplicitPermissionCommand,
        );
        $this->authenticate($actor)
            ->postJson('/api/accounts/commercial-plans', ['key' => 'roam-100', 'name_ar' => 'تجوال 100'], ['Referer' => 'http://localhost'])
            ->assertCreated();
        $planId = (int) CommercialPlan::query()->value('id');

        $this->authenticate($actor->fresh())
            ->postJson("/api/accounts/commercial-plans/{$planId}/prices", [
                'currency' => 'USD', 'sell_price' => '65.00', 'supplier_price' => '50.00', 'cost' => '45.00',
            ], ['Referer' => 'http://localhost'])
            ->assertCreated()->assertJsonPath('price.sell_price_minor', 6500)
            // The supplier baseline B is stored beside the sell, distinct from
            // the internal cost.
            ->assertJsonPath('price.supplier_price_minor', 5000)
            ->assertJsonPath('price.cost_minor', 4500)
            // The write answers the same shape the plan lists — never the raw
            // model (it did until the 2026-10-31 review).
            ->assertJson(fn ($json) => $json->has('price', fn ($price) => $price->hasAll([
                'id', 'currency', 'minor_unit_exponent', 'sell_price_minor', 'supplier_price_minor', 'cost_minor', 'tax_rate_bp',
                'tax_minor', 'fees', 'billing_cycle', 'effective_from', 'effective_to',
            ])->missing('commercial_plan_id')->missing('created_at')->missing('updated_at')));

        $this->authenticate($actor->fresh())
            ->getJson('/api/accounts/commercial-plans', ['Referer' => 'http://localhost'])
            ->assertOk()->assertJsonPath('plans.0.prices.0.cost_minor', 4500);
    }

    public function test_the_catalog_exposes_whether_data_block_plans_are_enabled(): void
    {
        // The admin UI reads this to hide new data-block / configuration creation
        // and selection while the feature is off (its default). The backend
        // enforces the boundary regardless; this is a drawing hint only.
        $actor = User::factory()->create();
        app(PlatformPermissionService::class)->bootstrapGrant(
            $actor, PlatformPermissionService::PLANS_MANAGE, new GrantExplicitPermissionCommand,
        );

        config(['accounts.dynamic_plans_enabled' => false]);
        $this->authenticate($actor)
            ->getJson('/api/accounts/commercial-plans', ['Referer' => 'http://localhost'])
            ->assertOk()->assertJsonPath('dynamic_plans_enabled', false);

        config(['accounts.dynamic_plans_enabled' => true]);
        $this->authenticate($actor->fresh())
            ->getJson('/api/accounts/commercial-plans', ['Referer' => 'http://localhost'])
            ->assertOk()->assertJsonPath('dynamic_plans_enabled', true);
    }

    public function test_a_data_block_parent_plan_is_refused_on_the_api_while_the_catalog_is_hidden(): void
    {
        // The UI hides the data-block kind chooser while the feature is off, but
        // the create endpoint accepted `configuration_kind=data_blocks` anyway
        // (the 2026-11-07 review gap). The backend now refuses it by name — and
        // flipping the flag restores it. A fixed plan is the control: the
        // refusal is specific to the data-block kind, not a blanket block.
        $actor = User::factory()->create();
        app(PlatformPermissionService::class)->bootstrapGrant(
            $actor, PlatformPermissionService::PLANS_MANAGE, new GrantExplicitPermissionCommand,
        );

        config(['accounts.dynamic_plans_enabled' => false]);

        // Control: a fixed plan still creates while the feature is off.
        $this->authenticate($actor)
            ->postJson('/api/accounts/commercial-plans', [
                'key' => 'fixed-while-off', 'name_ar' => 'ثابتة',
            ], ['Referer' => 'http://localhost'])
            ->assertCreated()->assertJsonPath('plan.configuration_kind', 'fixed');

        // The data-block parent plan is refused by name, and nothing is written.
        $this->authenticate($actor->fresh())
            ->postJson('/api/accounts/commercial-plans', [
                'key' => 'blocks-while-off', 'name_ar' => 'باقة مركّبة',
                'configuration_kind' => 'data_blocks', 'pricing_method' => 'component',
            ], ['Referer' => 'http://localhost'])
            ->assertUnprocessable()->assertJsonPath('code', 'plan_data_blocks_disabled');
        $this->assertDatabaseMissing('commercial_plans', ['key' => 'blocks-while-off']);

        // Flipping the flag restores creation.
        config(['accounts.dynamic_plans_enabled' => true]);
        $this->authenticate($actor->fresh())
            ->postJson('/api/accounts/commercial-plans', [
                'key' => 'blocks-while-on', 'name_ar' => 'باقة مركّبة',
                'configuration_kind' => 'data_blocks', 'pricing_method' => 'component',
            ], ['Referer' => 'http://localhost'])
            ->assertCreated()->assertJsonPath('plan.configuration_kind', 'data_blocks');
    }

    public function test_a_manager_can_link_only_a_read_only_provider_product(): void
    {
        $actor = User::factory()->create();
        app(PlatformPermissionService::class)->bootstrapGrant(
            $actor, PlatformPermissionService::PLANS_MANAGE, new GrantExplicitPermissionCommand,
        );
        $this->authenticate($actor)->postJson('/api/accounts/commercial-plans', [
            'key' => 'roam-100', 'name_ar' => 'تجوال 100',
        ], ['Referer' => 'http://localhost'])->assertCreated();
        $plan = CommercialPlan::query()->firstOrFail();
        $product = ProviderProduct::query()->create([
            'product_id' => 'cy-roam-100-0526', 'region_code' => 'CY',
            'product_type' => ProviderProduct::TYPE_UNKNOWN,
            'is_standby' => false, 'is_unlimited' => false, 'currency' => 'EUR',
        ]);

        $this->authenticate($actor->fresh())
            ->postJson("/api/accounts/commercial-plans/{$plan->id}/mappings", [
                'provider_product_id' => $product->id, 'direction' => 'new_activation',
            ], ['Referer' => 'http://localhost'])
            ->assertUnprocessable()->assertJsonPath('code', 'mapping_product_not_subscription');

        $this->authenticate($actor->fresh())
            ->postJson("/api/accounts/provider-products/{$product->id}/classification", [
                'product_type' => ProviderProduct::TYPE_SUBSCRIPTION_PLAN,
                'data_allowance_gb' => 100,
            ], ['Referer' => 'http://localhost'])
            ->assertOk()->assertJsonPath('provider_product.approved_subscription', true);

        $this->authenticate($actor->fresh())
            ->postJson("/api/accounts/commercial-plans/{$plan->id}/mappings", [
                'provider_product_id' => $product->id, 'direction' => 'new_activation',
            ], ['Referer' => 'http://localhost'])
            ->assertCreated()->assertJsonPath('mapping.product.product_id', 'cy-roam-100-0526')
            ->assertJson(fn ($json) => $json->has('mapping', fn ($mapping) => $mapping
                ->hasAll(['id', 'direction', 'region_code', 'service_type', 'account_constraint', 'product'])
                ->missing('commercial_plan_id')->missing('provider_product_id')->missing('created_at')));

        $this->assertDatabaseHas('audit_events', [
            'module' => 'accounts', 'action' => 'provider.product_classified', 'result' => 'success',
        ]);
    }

    public function test_captured_skus_must_be_classified_as_exactly_one_product_kind(): void
    {
        $actor = User::factory()->create();
        app(PlatformPermissionService::class)->bootstrapGrant(
            $actor, PlatformPermissionService::PLANS_MANAGE, new GrantExplicitPermissionCommand,
        );
        $product = ProviderProduct::query()->create([
            'product_id' => 'gr-future-access-0526', 'region_code' => 'GR',
            'product_type' => ProviderProduct::TYPE_UNKNOWN,
        ]);

        foreach ([ProviderProduct::TYPE_ACCESS_FEE, ProviderProduct::TYPE_STANDBY, ProviderProduct::TYPE_DATA_BLOCK] as $type) {
            $this->authenticate($actor->fresh())
                ->postJson("/api/accounts/provider-products/{$product->id}/classification", ['product_type' => $type], ['Referer' => 'http://localhost'])
                ->assertOk()->assertJsonPath('provider_product.approved_subscription', false);
        }

        $this->authenticate($actor->fresh())
            ->postJson("/api/accounts/provider-products/{$product->id}/classification", [
                'product_type' => ProviderProduct::TYPE_SUBSCRIPTION_PLAN,
            ], ['Referer' => 'http://localhost'])
            ->assertUnprocessable()->assertJsonPath('code', 'provider_product_classification_invalid');
    }

    public function test_a_manager_controls_plan_change_timing_independently_of_catalog_mapping(): void
    {
        $actor = User::factory()->create();
        app(PlatformPermissionService::class)->bootstrapGrant(
            $actor, PlatformPermissionService::PLANS_MANAGE, new GrantExplicitPermissionCommand,
        );
        $created = $this->authenticate($actor)->postJson('/api/accounts/commercial-plans', [
            'key' => 'timing-control', 'name_ar' => 'تحكم التوقيت',
            'is_unlimited' => true, 'plan_change_immediate_enabled' => true,
            'plan_change_next_cycle_enabled' => false,
        ], ['Referer' => 'http://localhost'])->assertCreated();
        $id = (int) $created->json('plan.id');
        $this->assertTrue($created->json('plan.plan_change_immediate_enabled'));
        $this->assertFalse($created->json('plan.plan_change_next_cycle_enabled'));

        $this->authenticate($actor->fresh())->patchJson("/api/accounts/commercial-plans/{$id}", [
            'name_ar' => 'تحكم التوقيت', 'is_unlimited' => true,
            'plan_change_immediate_enabled' => false,
            'plan_change_next_cycle_enabled' => true,
        ], ['Referer' => 'http://localhost'])
            ->assertOk()
            ->assertJsonPath('plan.plan_change_immediate_enabled', false)
            ->assertJsonPath('plan.plan_change_next_cycle_enabled', true);
    }

    private function authenticate(User $user): self
    {
        if (! UserTwoFactor::query()->where('user_id', $user->id)->exists()) {
            $factor = new UserTwoFactor;
            $factor->user_id = $user->id;
            $factor->secret = 'test-secret';
            $factor->confirmed_at = now();
            $factor->save();
        }

        $this->actingAs($user)->withSession(['2fa_verified_at' => time()]);
        $this->withHeaders(['Referer' => 'http://localhost']);

        return $this;
    }
}
