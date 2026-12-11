<?php

declare(strict_types=1);

namespace Tests\Feature\Plans;

use App\Models\User;
use App\Modules\Accounts\Models\CommercialPlanBlockRule;
use App\Modules\Accounts\Models\CommercialPlanConfiguration;
use App\Modules\Accounts\Services\Plans\CommercialCatalogQuery;
use App\Platform\Auth\Models\UserTwoFactor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\Plans\DataBlockPlanFixture;
use Tests\TestCase;

/**
 * The data-block admin routes: the one plan permission decides every read and
 * write, every write needs a fresh second factor, and the internal pricing
 * breakdown is on this protected surface only.
 */
final class DataBlockPlanAdminApiTest extends TestCase
{
    use DataBlockPlanFixture;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // The data-block catalog is hidden by default; this is the admin test
        // FOR that feature, so it is enabled here — creating or selecting a
        // configuration now requires the dynamic-catalog flag (owner 2026-11-07).
        config(['accounts.dynamic_plans_enabled' => true]);
    }

    public function test_a_manager_builds_a_priced_configuration_through_the_api(): void
    {
        $manager = $this->planManager();

        $plan = $this->authenticate($manager)->postJson('/api/accounts/commercial-plans', [
            'key' => 'local-priority', 'name_ar' => 'أولوية محلية', 'configuration_kind' => 'data_blocks',
            'pricing_method' => 'component', 'min_total_blocks' => 1, 'visible_in_new_activation' => true,
        ])->assertCreated()->assertJsonPath('plan.configuration_kind', 'data_blocks')->json('plan.id');

        foreach ([[50, 9], [500, 40]] as [$size, $max]) {
            $this->postJson("/api/accounts/commercial-plans/{$plan}/block-rules", ['block_size_gb' => $size, 'max_quantity' => $max])
                ->assertOk()->assertJsonPath('block_rule.max_quantity', $max);
        }
        $this->postJson("/api/accounts/commercial-plans/{$plan}/prices", ['currency' => 'USD', 'sell_price' => '40.00'])->assertCreated();
        $this->postJson("/api/accounts/commercial-plans/{$plan}/block-prices", ['block_size_gb' => 50, 'currency' => 'USD', 'unit_sell_price' => '20.00'])
            ->assertCreated()->assertJsonPath('block_price.unit_sell_price_minor', 2000);
        $this->postJson("/api/accounts/commercial-plans/{$plan}/block-prices", ['block_size_gb' => 500, 'currency' => 'USD', 'unit_sell_price' => '100.00'])->assertCreated();

        $configuration = $this->postJson("/api/accounts/commercial-plans/{$plan}/configurations", [
            'blocks' => [['block_size_gb' => 500, 'quantity' => 1], ['block_size_gb' => 50, 'quantity' => 2]],
        ])->assertCreated()
            ->assertJsonPath('configuration.blocks_key', '50x2+500x1')
            ->assertJsonPath('configuration.published_new_activation', false)
            ->assertJsonPath('configuration.usd_preview.sell_price_minor', 18000)
            ->assertJsonPath('configuration.usd_preview.pricing_basis', 'component_formula')
            ->json('configuration.id');

        $this->patchJson("/api/accounts/commercial-plan-configurations/{$configuration}", ['published_new_activation' => true])
            ->assertOk()->assertJsonPath('configuration.published_new_activation', true);
        // A fixed final price replaces the formula for this configuration.
        $this->postJson("/api/accounts/commercial-plan-configurations/{$configuration}/prices", ['currency' => 'USD', 'sell_price' => '150.00'])
            ->assertCreated()
            ->assertJsonPath('configuration.usd_preview.sell_price_minor', 15000)
            ->assertJsonPath('configuration.usd_preview.pricing_basis', 'fixed_price');

        $this->getJson('/api/accounts/commercial-plans')->assertOk()
            ->assertJsonPath('plans.0.data_blocks.pricing_method', 'component')
            ->assertJsonPath('plans.0.data_blocks.configurations.0.id', $configuration)
            ->assertJsonPath('plans.0.data_blocks.configurations.0.usd_preview.sell_price_minor', 15000)
            ->assertJsonCount(2, 'plans.0.data_blocks.block_rules');

        $this->postJson("/api/accounts/commercial-plans/{$plan}/configurations", [
            'blocks' => [['block_size_gb' => 50, 'quantity' => 2], ['block_size_gb' => 500, 'quantity' => 1]],
        ])->assertStatus(409)->assertJsonPath('code', 'configuration_duplicate');
        $this->postJson("/api/accounts/commercial-plans/{$plan}/configurations", [
            'blocks' => [['block_size_gb' => 50, 'quantity' => 1], ['block_size_gb' => 50, 'quantity' => 1]],
        ])->assertStatus(422)->assertJsonPath('code', 'block_quantities_invalid');
        $this->postJson("/api/accounts/commercial-plans/{$plan}/configurations", ['blocks' => [['block_size_gb' => 50, 'quantity' => 10]]])
            ->assertStatus(422)->assertJsonPath('code', 'configuration_quantity_above_maximum');
        $this->patchJson("/api/accounts/commercial-plans/{$plan}", ['configuration_kind' => 'fixed'])
            ->assertStatus(409)->assertJsonPath('code', 'plan_configuration_kind_immutable');
    }

    public function test_every_data_block_route_refuses_somebody_without_the_plan_permission(): void
    {
        $plan = $this->dataBlockPlan();
        $configuration = $this->publishedConfiguration($plan, [50 => 1]);
        $rule = CommercialPlanBlockRule::query()->where('block_size_gb', 500)->firstOrFail();
        // An administrator does not hold an EXPLICIT_ONLY key by role.
        $admin = User::factory()->create();
        $admin->forceFill(['role' => User::ROLE_ADMIN, 'is_admin' => true])->save();
        $this->authenticate($admin->fresh());

        foreach ([
            ['post', "/api/accounts/commercial-plans/{$plan->id}/block-rules", ['block_size_gb' => 50, 'max_quantity' => 1]],
            ['delete', "/api/accounts/commercial-plan-block-rules/{$rule->id}", []],
            ['post', "/api/accounts/commercial-plans/{$plan->id}/configurations", ['blocks' => [['block_size_gb' => 50, 'quantity' => 2]]]],
            ['patch', "/api/accounts/commercial-plan-configurations/{$configuration->id}", ['published_new_activation' => false]],
            ['post', "/api/accounts/commercial-plans/{$plan->id}/block-prices", ['block_size_gb' => 50, 'currency' => 'USD', 'unit_sell_price' => '1.00']],
            ['post', "/api/accounts/commercial-plan-configurations/{$configuration->id}/prices", ['currency' => 'USD', 'sell_price' => '1.00']],
        ] as [$method, $uri, $body]) {
            $this->json($method, $uri, $body)->assertForbidden()->assertJsonPath('code', 'plan_forbidden');
        }
        $this->getJson('/api/accounts/commercial-plans')->assertForbidden();

        $this->assertSame(40, $rule->fresh()->max_quantity);
        $this->assertTrue($configuration->fresh()->published_new_activation);
        $this->assertSame(1, CommercialPlanConfiguration::query()->count());
    }

    public function test_every_data_block_write_needs_a_fresh_second_factor(): void
    {
        $plan = $this->dataBlockPlan();
        $configuration = $this->publishedConfiguration($plan, [50 => 1]);
        $this->authenticate($this->planManager());
        $this->withSession(['2fa_verified_at' => time() - 3600]);

        foreach ([
            ['post', "/api/accounts/commercial-plans/{$plan->id}/block-rules", ['block_size_gb' => 50, 'max_quantity' => 1]],
            ['post', "/api/accounts/commercial-plans/{$plan->id}/configurations", ['blocks' => [['block_size_gb' => 50, 'quantity' => 2]]]],
            ['patch', "/api/accounts/commercial-plan-configurations/{$configuration->id}", ['published_new_activation' => false]],
            ['post', "/api/accounts/commercial-plans/{$plan->id}/block-prices", ['block_size_gb' => 50, 'currency' => 'USD', 'unit_sell_price' => '1.00']],
            ['post', "/api/accounts/commercial-plan-configurations/{$configuration->id}/prices", ['currency' => 'USD', 'sell_price' => '1.00']],
        ] as [$method, $uri, $body]) {
            $this->json($method, $uri, $body)->assertForbidden();
        }
        $this->assertTrue($configuration->fresh()->published_new_activation);
        $this->assertSame(1, CommercialPlanConfiguration::query()->count());

        // Control: the same manager with a fresh factor may write.
        $this->withSession(['2fa_verified_at' => time()]);
        $this->patchJson("/api/accounts/commercial-plan-configurations/{$configuration->id}", ['published_new_activation' => false])->assertOk();
    }

    public function test_only_the_admin_view_carries_the_pricing_breakdown(): void
    {
        config(['accounts.dynamic_plans_enabled' => true]);
        $this->frozenActivationSelection();

        $admin = $this->authenticate($this->planManager())->getJson('/api/accounts/commercial-plans')->assertOk();
        $this->assertSame(['base', 'block', 'block'], array_column($admin->json('plans.0.data_blocks.configurations.0.usd_preview.components'), 'kind'));

        $offer = app(CommercialCatalogQuery::class)->configurationOffersAnyRegion('new_activation', 'USD')[0];
        $this->assertStringNotContainsString('components', (string) json_encode($offer));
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
