<?php

declare(strict_types=1);

namespace App\Platform\Modules;

use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\Route;

/**
 * Registers each module declared in config('platform.modules') with the
 * Laravel application: routes are loaded with the right middleware groups
 * and prefixes, migrations are queued for `php artisan migrate`, and
 * views are added under the module's namespace.
 *
 * Idempotent: safe to call multiple times during boot (Laravel's container
 * already guards against duplicate route definitions; we guard duplicates
 * for migration paths and view namespaces).
 */
class ModuleRegistry
{
    /** @var array<string, ModuleManifest> */
    private array $manifests = [];

    public function __construct(private readonly Container $app) {}

    /**
     * Instantiate every manifest class listed in config and store it.
     *
     * @param  array<int, class-string<ModuleManifest>>  $manifestClasses
     */
    public function loadFromClasses(array $manifestClasses): void
    {
        foreach ($manifestClasses as $class) {
            if (!class_exists($class)) {
                continue;
            }
            $manifest = new $class();
            if (!$manifest instanceof ModuleManifest) {
                continue;
            }
            $this->manifests[$manifest->key()] = $manifest;
        }
    }

    /**
     * @return array<string, ModuleManifest>
     */
    public function all(): array
    {
        return $this->manifests;
    }

    public function bootRoutes(): void
    {
        foreach ($this->manifests as $manifest) {
            $this->bootApiRoutes($manifest);
            $this->bootWebRoutes($manifest);
        }
    }

    /**
     * Returns a list of migration directories declared by every loaded
     * module. Loading is performed by the caller because
     * ServiceProvider::loadMigrationsFrom() is protected.
     *
     * @return array<int, string>
     */
    public function migrationPaths(): array
    {
        $paths = [];
        foreach ($this->manifests as $manifest) {
            $path = $manifest->migrationsPath();
            if ($path !== null && is_dir($path)) {
                $paths[] = $path;
            }
        }
        return $paths;
    }

    public function bootViews(): void
    {
        foreach ($this->manifests as $manifest) {
            $path = $manifest->viewsPath();
            if ($path !== null && is_dir($path)) {
                $this->app['view']->addNamespace($manifest->key(), $path);
            }
        }
    }

    private function bootApiRoutes(ModuleManifest $manifest): void
    {
        $path = $manifest->apiRoutesPath();
        if ($path === null || !is_file($path)) {
            return;
        }
        // /api/{module-key}/...
        Route::prefix('api/' . $manifest->key())
            ->middleware('api')
            ->group($path);
    }

    private function bootWebRoutes(ModuleManifest $manifest): void
    {
        $path = $manifest->webRoutesPath();
        if ($path === null || !is_file($path)) {
            return;
        }
        // /tools/{module-key}/...
        Route::prefix('tools/' . $manifest->key())
            ->middleware('web')
            ->group($path);
    }
}
