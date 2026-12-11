<?php

declare(strict_types=1);

use App\Modules\StarlinkHelper\Http\Middleware\TelegramWebhookSecret;
use App\Platform\Auth\Middleware\EnsureAdmin;
use App\Platform\Auth\Middleware\EnsurePermission;
use App\Platform\Auth\Middleware\EnsureTwoFactorVerified;
use App\Platform\Auth\Middleware\RequiresFreshTwoFactor;
use App\Platform\Auth\Middleware\RequireTokenAbility;
use App\Platform\Support\ApiErrorEnvelope;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\HandleCors;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'telegram.secret' => TelegramWebhookSecret::class,
            '2fa.verified' => EnsureTwoFactorVerified::class,
            '2fa.fresh' => RequiresFreshTwoFactor::class,
            'token.ability' => RequireTokenAbility::class,
            'admin' => EnsureAdmin::class,
            // `permission:<key>` — states a route's authorization decision
            // where the route table can see it. See EnsurePermission.
            'permission' => EnsurePermission::class,
        ]);

        /*
         * Trusted proxies — a DEPLOYMENT CONTRACT, not a default.
         *
         * `trustProxies(at: '*')` was here, and it is not "trust the whole
         * chain": Laravel maps `*` to "trust the immediate peer", after which
         * Symfony walks `X-Forwarded-For` from the right, discards trusted
         * hops, and returns the first untrusted entry — which, with only the
         * peer trusted, is whatever the caller wrote. `$request->ip()` was
         * therefore attacker-supplied, and it was the only variable part of the
         * login, pairing and 2FA-challenge throttle keys.
         *
         * The value now comes from `TRUSTED_PROXIES` and defaults to trusting
         * nothing, so an unconfigured deployment loses IP granularity rather
         * than gaining a forgeable identity. See config/trustedproxy.php for the
         * exact value the infrastructure team must supply.
         */
        // Deliberately NOT set here: this closure runs before the config
        // repository exists, so the value has to be resolved lazily. Laravel's
        // TrustProxies middleware falls back to `config('trustedproxy.proxies')`
        // at request time when no value is set here, which is where the
        // contract lives.

        // Stateful cookie auth for the React dashboard via Sanctum.
        $middleware->statefulApi();

        // The Telegram webhook is a server-to-server POST and must be exempt
        // from request-forgery checks. Authenticity is enforced by the
        // X-Telegram-Bot-Api-Secret-Token header (TelegramWebhookSecret).
        //
        // Laravel 13: the CSRF middleware was renamed VerifyCsrfToken →
        // PreventRequestForgery, and the config method validateCsrfTokens()
        // was renamed preventRequestForgery(). The new middleware also
        // performs Sec-Fetch-Site origin verification, which we keep on
        // (default) for the rest of the app.
        $middleware->preventRequestForgery(except: [
            'api/starlink/telegram/webhook',
            'api/telegram/webhook',           // legacy v1 — redirected to the new path
            'telegram/webhook',
        ]);

        // CORS for the Chrome extension and any future browser dashboard.
        // Origin allow-list is config-driven (config/cors.php → ALLOWED_ORIGINS).
        // HandleCors is in Laravel 13's default global stack, but prepending
        // it explicitly keeps ordering predictable if the stack changes.
        $middleware->prepend(HandleCors::class);

        // Unauthenticated guest behavior:
        //   - /api/* paths ALWAYS return 401 JSON, regardless of the
        //     caller's Accept header. An API endpoint should never
        //     redirect to an HTML login page — that leaks auth shape
        //     to monitoring probes / external tooling and surfaces as
        //     a 500 (RouteNotFoundException) when no `login` named
        //     route exists, which is the case here.
        //   - Browser paths (/tools/*, /admin/*, /dashboard, …) get
        //     redirected to the literal /login path, which the SPA
        //     catch-all in routes/web.php serves. We deliberately use
        //     a path string instead of route('login') so the auth
        //     middleware never has to look up a named route.
        $middleware->redirectGuestsTo(static function (Request $request): ?string {
            if ($request->is('api/*')) {
                return null;
            }

            return '/login';
        });
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontReport([
            AuthorizationException::class,
        ]);

        // Render exceptions as JSON for any /api/* path, regardless of
        // the caller's Accept header. The default behavior renders HTML
        // when Accept != application/json — fine for the SPA (axios
        // sends the header) but wrong for plain curl probes / monitoring
        // tooling, which would receive an HTML 401 from a route that
        // is structurally a JSON API. Pairs with the redirectGuestsTo
        // override above: together they make /api/* always return JSON.
        $exceptions->shouldRenderJsonWhen(static function (Request $request, Throwable $e): bool {
            if ($request->is('api/*')) {
                return true;
            }

            return $request->expectsJson();
        });

        // And the same {code, message} envelope every controller answers
        // with, instead of Laravel's English defaults (FE-04).
        ApiErrorEnvelope::register($exceptions);
    })
    ->create();
