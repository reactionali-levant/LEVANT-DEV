<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Modules\StarlinkIntake\Manifest;
use App\Platform\Modules\ModuleRegistry;
use Tests\TestCase;

final class ModuleBootTest extends TestCase
{
    public function test_module_manifest_loads_via_registry(): void
    {
        /** @var ModuleRegistry $registry */
        $registry = $this->app->make(ModuleRegistry::class);
        $manifests = $registry->all();

        $this->assertArrayHasKey('starlink-intake', $manifests, 'Intake manifest must load via ModuleRegistry.');
        $this->assertInstanceOf(Manifest::class, $manifests['starlink-intake']);
    }

    public function test_config_is_merged(): void
    {
        $this->assertSame('https://api.telegram.org', config('starlink_intake.api_base_url'));
        $this->assertSame('new_activation', config('starlink_intake.commands./جديد'));
    }
}
