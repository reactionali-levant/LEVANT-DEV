<?php

declare(strict_types=1);

namespace App\Modules\StarlinkHelper;

use App\Modules\Accounts\Services\ProviderSync\ProviderSyncAccess;
use App\Modules\StarlinkHelper\Mailbox\Contracts\MailboxReaderContract;
use App\Modules\StarlinkHelper\Mailbox\Native\NativeImapMailboxReader;
use App\Modules\StarlinkHelper\Services\AccountAliasResolver;
use App\Modules\StarlinkHelper\Services\CodeRequestService;
use App\Modules\StarlinkHelper\Services\MailCodeService;
use App\Modules\StarlinkHelper\Services\Operations\OperationsSyncAccess;
use App\Modules\StarlinkHelper\Services\PasswordResetMailService;
use App\Modules\StarlinkHelper\Services\RecentMailboxMessagesService;
use App\Modules\StarlinkHelper\Services\ResetLinkExtractor;
use App\Modules\StarlinkHelper\Services\ResetLinkRoute;
use App\Modules\StarlinkHelper\Services\Telegram\OpsReportTelegramClient;
use App\Modules\StarlinkHelper\Services\Telegram\TelegramClient;
use App\Modules\StarlinkHelper\Services\Telegram\TelegramMessageFormatter;
use App\Modules\StarlinkHelper\Services\VerificationCodeExtractor;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

/**
 * Module-local service provider. Owns:
 *   - DI bindings for the module's services.
 *   - Module-specific rate limiters.
 *   - The starlink_helper.* config file.
 *
 * Routes / migrations / views are loaded by the Platform's ModuleRegistry
 * via the Manifest, so this provider doesn't touch them.
 */
class ModuleServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/config/starlink_helper.php', 'starlink_helper');

        // Mailbox foundation. The contract is the only type the
        // services typehint; the binding picks the actual
        // implementation. Native ext-imap is the sole option today;
        // a future Webklex-backed implementation will land beside
        // NativeImapMailboxReader and the binding will switch on a
        // config flag (NOT in this pass — see PASS 2 in the IMAP
        // migration plan).
        //
        // Bound (not singleton): each fetchLatest() call constructs a
        // fresh reader via $container->makeWith(...) so the per-call
        // host/port/timeouts can vary if config changes mid-process.
        $this->app->bind(MailboxReaderContract::class, NativeImapMailboxReader::class);

        // Direct sync's access seam. The Accounts module decides; which
        // accounts the extension may write is the operations surface's rule,
        // and the Central Account Access work replaces it here.
        $this->app->bind(ProviderSyncAccess::class, OperationsSyncAccess::class);

        $this->app->singleton(AccountAliasResolver::class, fn ($app) => new AccountAliasResolver(
            $app['config']->get('starlink_helper.aliases', []),
        ));

        $this->app->singleton(VerificationCodeExtractor::class, fn ($app) => new VerificationCodeExtractor(
            $app['config']->get('starlink_helper.verification', []),
        ));

        $this->app->singleton(MailCodeService::class, fn ($app) => new MailCodeService(
            $app['config']->get('starlink_helper.imap', []),
            $app->make(VerificationCodeExtractor::class),
            $app,
        ));

        // Beside MailCodeService rather than inside it: same mailbox, same
        // credential, different question. See the class docblock.
        $this->app->singleton(RecentMailboxMessagesService::class, fn ($app) => new RecentMailboxMessagesService(
            $app['config']->get('starlink_helper.imap', []),
            $app,
        ));

        $this->app->singleton(ResetLinkExtractor::class, fn ($app) => new ResetLinkExtractor(
            hosts: (array) $app['config']->get('starlink_helper.password_reset.link_hosts', []),
            routes: ResetLinkRoute::fromPaths(
                $app['config']->get('starlink_helper.password_reset.link_path_direct'),
                $app['config']->get('starlink_helper.password_reset.link_path_wrapper'),
            ),
        ));

        $this->app->singleton(PasswordResetMailService::class, fn ($app) => new PasswordResetMailService(
            $app['config']->get('starlink_helper.imap', []),
            $app['config']->get('starlink_helper.password_reset', []),
            $app->make(ResetLinkExtractor::class),
            $app,
        ));

        $this->app->singleton(CodeRequestService::class, fn ($app) => new CodeRequestService(
            $app->make(AccountAliasResolver::class),
            $app->make(MailCodeService::class),
        ));

        $this->app->singleton(TelegramClient::class, fn ($app) => new TelegramClient(
            $app->make(HttpFactory::class),
            $app['config']->get('starlink_helper.telegram', []),
        ));

        $this->app->singleton(TelegramMessageFormatter::class, fn () => new TelegramMessageFormatter);

        // The ops report bot: its own token, its own client, its own limits.
        // Nothing shared with the code bot above, so a bad update or an outage
        // on one cannot reach the other.
        $this->app->singleton(OpsReportTelegramClient::class, fn ($app) => new OpsReportTelegramClient(
            $app->make(HttpFactory::class),
            (array) config('starlink_helper.ops_report', []),
        ));
    }

    public function boot(): void
    {
        // The operations bridge gets its own budget rather than sharing the code
        // limiter. Different shapes of work: a code request is one person
        // waiting on one email, while Execute All fires a burst of calls in a
        // couple of seconds, and folding them together would let a report send
        // starve a code fetch.
        RateLimiter::for('starlink-operations', function (Request $request) {
            $perMinute = (int) config('starlink_helper.ops_report.per_minute', 6);
            $key = $request->user()?->getAuthIdentifier() ?: $request->ip();

            // Generous relative to per_minute: one Execute All is a reserve, a
            // commit and a report, and the ceiling that matters is how many
            // REPORTS a person can send.
            return Limit::perMinute(max($perMinute * 5, 20))->by('starlink-ops:'.$key);
        });

        /*
         * The supplier's own budget, separate again.
         *
         * The work is one account at a time through a provider UI — a mailbox
         * of seventy-five, paid over a session. This is a floor under a stuck
         * retry loop, not a throughput limit, and it is deliberately not shared
         * with `starlink-operations`: the supplier is an external party, and an
         * employee's Execute All burst must not be able to exhaust their
         * capture budget or the other way round.
         */
        RateLimiter::for('starlink-provider-billing', function (Request $request) {
            $key = $request->user()?->getAuthIdentifier() ?: $request->ip();

            return Limit::perMinute(30)->by('starlink-pb:'.$key);
        });

        RateLimiter::for('starlink-code', function (Request $request) {
            $perMinute = (int) config('starlink_helper.rate_limit.api_per_minute', 10);
            $key = $request->user()?->getAuthIdentifier() ?: $request->ip();

            return Limit::perMinute($perMinute)->by('starlink-code:'.$key);
        });

        // Module console commands. These were previously unregistered — the
        // documented `starlink:*` commands silently did not exist on artisan.
        // Extension tokens come from the dashboard pairing flow only: the old
        // `starlink:issue-extension-token` (never registered, and minting an
        // ability the code routes refuse) and `starlink:hash-token` (hashing a
        // shared bearer nothing ever read) are deleted.
        if ($this->app->runningInConsole()) {
            $this->commands([
                Console\Commands\GrantTelegramAccessCommand::class,
                Console\Commands\PruneMailBotUpdatesCommand::class,
                Console\Commands\SetMailBotCommandsCommand::class,
            ]);

            $this->app->booted(function (): void {
                // The mail-code bot's update-id claims only need to outlive
                // Telegram's retry window.
                $this->app->make(Schedule::class)->command('starlink:prune-telegram-updates')->hourly();
            });
        }
    }
}
