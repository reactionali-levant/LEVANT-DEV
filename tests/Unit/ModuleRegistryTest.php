<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Modules\StarlinkHelper\Manifest;
use App\Platform\Modules\ModuleManifest;
use App\Platform\Modules\ModuleRegistry;
use Illuminate\Container\Container;
use PHPUnit\Framework\TestCase;

class ModuleRegistryTest extends TestCase
{
    public function test_loads_manifest_classes_into_registry(): void
    {
        $registry = new ModuleRegistry(new Container());
        $registry->loadFromClasses([Manifest::class]);

        $manifests = $registry->all();

        $this->assertCount(1, $manifests);
        $this->assertArrayHasKey('starlink', $manifests);
        $this->assertInstanceOf(ModuleManifest::class, $manifests['starlink']);
    }

    public function test_silently_skips_missing_or_invalid_classes(): void
    {
        $registry = new ModuleRegistry(new Container());
        $registry->loadFromClasses([
            Manifest::class,
            'App\\Does\\Not\\Exist',
            \stdClass::class,                  // not a manifest
        ]);

        // Only the valid one survives.
        $this->assertCount(1, $registry->all());
    }

    public function test_starlink_manifest_declares_expected_permissions(): void
    {
        $manifest = new Manifest();
        $perms = $manifest->permissions();

        $this->assertContains('starlink.code.request', $perms);
        $this->assertContains('starlink.aliases.manage', $perms);
        $this->assertContains('starlink.audit.view', $perms);
    }

    public function test_starlink_manifest_paths_exist_on_disk(): void
    {
        $manifest = new Manifest();
        $this->assertFileExists($manifest->apiRoutesPath());
        $this->assertFileExists($manifest->webRoutesPath());
        $this->assertDirectoryExists($manifest->migrationsPath());
        $this->assertDirectoryExists($manifest->viewsPath());
    }

    public function test_migration_paths_returns_existing_dirs_only(): void
    {
        $registry = new ModuleRegistry(new Container());
        $registry->loadFromClasses([Manifest::class]);

        $paths = $registry->migrationPaths();

        $this->assertNotEmpty($paths);
        foreach ($paths as $p) {
            $this->assertDirectoryExists($p);
        }
    }
}
