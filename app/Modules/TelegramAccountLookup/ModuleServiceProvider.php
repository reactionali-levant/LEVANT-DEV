<?php

declare(strict_types=1);

namespace App\Modules\TelegramAccountLookup;

use App\Modules\Accounts\Services\AccountCapabilities;
use App\Modules\Accounts\Services\AccountScopeResolver;
use App\Modules\TelegramAccountLookup\Console\Commands\PruneLookupUpdatesCommand;
use App\Modules\TelegramAccountLookup\Console\Commands\ReportLegacyLookupUsersCommand;
use App\Modules\TelegramAccountLookup\Console\Commands\SimulateLookupUpdateCommand;
use App\Modules\TelegramAccountLookup\Services\AccountLookupBotService;
use App\Modules\TelegramAccountLookup\Services\AccountSearchService;
use App\Modules\TelegramAccountLookup\Services\Telegram\LookupTelegramClient;
use App\Platform\Auth\Services\PlatformPermissionService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\ServiceProvider;

/**
 * Module-local provider: owns telegram_account_lookup.* config and this bot's
 * bindings. Routes and migrations load via the Manifest.
 *
 * The Telegram client is bound with this module's config only — it never sees
 * the intake bot's token, which is what keeps "separate bots" true at runtime
 * and not merely on paper.
 */
final class ModuleServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/config/telegram_account_lookup.php', 'telegram_account_lookup');

        $this->app->singleton(LookupTelegramClient::class, fn ($app) => new LookupTelegramClient(
            $app->make(HttpFactory::class),
            (array) $app['config']->get('telegram_account_lookup', []),
        ));

        // Bound, not shared: it holds an AccountScopeResolver, whose per-user
        // cache must not outlive the request that built it.
        $this->app->bind(AccountSearchService::class, fn ($app) => new AccountSearchService(
            $app->make(AccountScopeResolver::class),
            (array) $app['config']->get('telegram_account_lookup.search', []),
        ));

        $this->app->bind(AccountLookupBotService::class, fn ($app) => new AccountLookupBotService(
            $app->make(Services\LookupIdentityResolver::class),
            $app->make(AccountSearchService::class),
            $app->make(Services\AccountCardFormatter::class),
            $app->make(AccountCapabilities::class),
            $app->make(LookupTelegramClient::class),
            $app->make(Services\LookupAudit::class),
            $app->make(PlatformPermissionService::class),
            (array) $app['config']->get('telegram_account_lookup', []),
        ));
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([
                PruneLookupUpdatesCommand::class,
                ReportLegacyLookupUsersCommand::class,
                SimulateLookupUpdateCommand::class,
            ]);

            $this->app->booted(function (): void {
                /** @var Schedule $schedule */
                $schedule = $this->app->make(Schedule::class);
                // Dedup claims and stale selections are both short-lived.
                $schedule->command('telegram-lookup:prune')->hourly();
            });
        }
    }
}
