<?php

declare(strict_types=1);

namespace Tests\Feature\Plans;

use App\Modules\Accounts\Services\Plans\CommercialCatalogQuery;
use App\Modules\Accounts\Services\Plans\PlanCatalogException;
use App\Modules\Accounts\Services\Plans\PlanConfigurationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\Plans\DataBlockPlanFixture;
use Tests\TestCase;

/**
 * Data-block configurations are HIDDEN by default and re-enablable (owner
 * 2026-11-07): the system runs on fixed plans, no account uses a configuration,
 * and new configuration CREATION and SELECTION are gated behind the existing
 * `accounts.dynamic_plans_enabled` flag without deleting any code or data. This
 * proves both halves of the gate, and that existing data is untouched.
 */
final class ConfigurableCatalogHiddenTest extends TestCase
{
    use DataBlockPlanFixture;
    use RefreshDatabase;

    public function test_creation_and_selection_are_hidden_when_the_flag_is_off(): void
    {
        // Build a published configuration with the catalog enabled, so there is
        // real data to hide (never deleted).
        config(['accounts.dynamic_plans_enabled' => true]);
        $plan = $this->dataBlockPlan(key: 'db-hidden', productId: 'cy-hidden-test');
        $this->basePrice($plan, '40.00');
        $this->blockPrice($plan, 50, '20.00');
        $configuration = $this->publishedConfiguration($plan, [50 => 1]);

        $catalog = app(CommercialCatalogQuery::class);

        // Enabled: the configuration is offered for a new activation.
        $this->assertNotEmpty($catalog->configurationOffersAnyRegion('new_activation', 'USD'));

        // Hidden by default: no configuration is offered on ANY surface — new
        // activation and plan change both funnel through the one choke point.
        config(['accounts.dynamic_plans_enabled' => false]);
        $this->assertSame([], $catalog->configurationOffersAnyRegion('new_activation', 'USD'));
        $this->assertSame([], $catalog->configurationOffersAnyRegion('plan_change', 'USD'));

        // The existing configuration and its plan still exist (hidden, not
        // deleted): re-enabling brings the offer straight back.
        $this->assertDatabaseHas('commercial_plan_configurations', ['id' => $configuration->id]);
        config(['accounts.dynamic_plans_enabled' => true]);
        $this->assertNotEmpty($catalog->configurationOffersAnyRegion('new_activation', 'USD'));

        // And while hidden, a NEW configuration cannot be created.
        config(['accounts.dynamic_plans_enabled' => false]);
        try {
            app(PlanConfigurationService::class)->createConfiguration($this->planManager(), $plan, [50 => 2]);
            $this->fail('creating a configuration while the catalog is hidden should be refused');
        } catch (PlanCatalogException $e) {
            $this->assertSame('configuration_catalog_disabled', $e->getMessage());
        }
    }
}
