<?php

declare(strict_types=1);

namespace App\Platform;

use App\Platform\Auth\Services\TotpService;
use App\Platform\Auth\Services\TwoFactorService;
use App\Platform\Extensions\ExtensionRegistry;
use App\Platform\Modules\ModuleRegistry;
use Illuminate\Support\ServiceProvider;

/**
 * The single entry-point that Laravel boots for the platform layer.
 *
 * Responsibilities:
 *   - register the ModuleRegistry as a singleton.
 *   - load every module declared in config('platform.modules').
 *   - boot each module's routes, migrations, and views via the registry.
 *
 * Modules themselves never appear in bootstrap/providers.php — adding a new
 * tool is a single config line.
 */
class PlatformServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/config/platform.php', 'platform');

        $this->app->singleton(ModuleRegistry::class, function ($app) {
            $registry = new ModuleRegistry($app);
            $registry->loadFromClasses((array) $app['config']->get('platform.modules', []));

            return $registry;
        });

        // TOTP service — issuer is the visible label inside the user's
        // authenticator app, sourced from APP_NAME so it matches the brand.
        $this->app->singleton(TotpService::class, fn ($app) => new TotpService(
            (string) ($app['config']->get('app.name') ?: 'Internal Tools'),
        ),
        );

        $this->app->singleton(TwoFactorService::class);

        // Stateless now — reads from the browser_extensions table.
        $this->app->singleton(ExtensionRegistry::class);
    }

    public function boot(): void
    {
        /** @var ModuleRegistry $registry */
        $registry = $this->app->make(ModuleRegistry::class);

        $registry->bootRoutes();
        $registry->bootViews();

        // loadMigrationsFrom() is protected on ServiceProvider, so the
        // Platform provider performs the actual call from inside its own
        // class scope using paths reported by the registry.
        foreach ($registry->migrationPaths() as $path) {
            $this->loadMigrationsFrom($path);
        }

        // Platform-owned translations only — UI views live in resources/js
        // (React) and the single Blade shell (resources/views/app.blade.php).
        $this->loadTranslationsFrom(__DIR__.'/lang', 'platform');

        // The whole codebase calls these as default-namespace dot-forms
        // (__('platform.x'), __('auth.x')) — not the platform:: hint form.
        // Register the directory as a real translation path so those resolve;
        // this also lets our auth.php override Laravel's built-in English
        // auth lines. Without it every such call leaks the literal key string
        // (or framework English) to the user. Covered by BackendI18nResolutionTest.
        $this->app['translator']->getLoader()->addPath(__DIR__.'/lang');

        if ($this->app->runningInConsole()) {
            $this->commands([
                Console\MakeAdminCommand::class,
                Console\LocalTwoFactorCodeCommand::class,
                Console\InviteUserCommand::class,
                Console\GrantExplicitPermissionCommand::class,
                Console\VerifyRuntimeCommand::class,
                Console\EstateHealthCommand::class,
                Console\PrunePairingCodesCommand::class,
                Console\BuildExtensionReleaseCommand::class,
                Console\VerifyUserAssignmentsCommand::class,
                Console\TelegramBotStatusCommand::class,
            ]);
        }
    }
}
