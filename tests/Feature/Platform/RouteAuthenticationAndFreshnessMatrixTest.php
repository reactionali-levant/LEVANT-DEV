<?php

declare(strict_types=1);

namespace Tests\Feature\Platform;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Route as RouteFacade;
use Tests\TestCase;

/**
 * The authorization matrix, generated from the router rather than written by hand.
 *
 * A hand-maintained list of protected endpoints is wrong the moment somebody adds
 * a route and forgets the list — and that is exactly when it matters. So this
 * reads Laravel's actual route collection and fails when a route appears that it
 * cannot account for.
 *
 * ## What this test can and cannot prove
 *
 * It proves *structural* protection: that every state-changing platform route sits
 * behind authentication, that destructive ones additionally require verified and
 * fresh two-factor, and that no unauthenticated route has appeared outside the
 * small set that is deliberately public.
 *
 * It does not prove role scoping — whether a Sender can reach an Employee's data
 * is a question about behaviour, not middleware, and it is answered by the role
 * matrix tests in the module suites. Confusing the two would be worse than having
 * neither, because a route can be perfectly authenticated and still leak.
 *
 * ## Why this file was renamed
 *
 * It was `RouteAuthorizationMatrixTest`, and the caveat above was already
 * written in it — but a green suite is read by its name, not by its docblock.
 * `POST /pairing` was authenticated, fresh-2FA gated and completely unauthorized,
 * so a sender could mint a browser-extension token while a file called the route
 * *authorization* matrix passed. The name is now what the assertions are, and the
 * missing half lives in `RouteAuthorizationClassificationTest`, which requires
 * every route to declare where its authorization decision comes from.
 *
 * ## Why the allow-list is explicit
 *
 * The unauthenticated set is enumerated by exact URI. Anything else public is a
 * failure, so adding a public endpoint is a decision somebody has to write down
 * here and a reviewer gets to see.
 */
final class RouteAuthenticationAndFreshnessMatrixTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Routes that are deliberately reachable without a session.
     *
     * Webhooks authenticate by shared secret header rather than by session — the
     * caller is Telegram, which has no session — and each is enumerated so a new
     * public route cannot arrive unnoticed.
     */
    private const PUBLIC_URIS = [
        // Webhooks. The caller is Telegram, which has no session; each verifies a
        // shared secret header inside its own middleware.
        'api/starlink-intake/telegram/webhook',
        'api/telegram-lookup/webhook',
        'api/starlink/telegram/webhook',

        // Authentication entry points. You cannot be authenticated in order to
        // log in, and an invite is by definition presented by someone who has no
        // account yet.
        'api/platform/login',
        'api/platform/invite',
        'api/platform/invite/accept',
        'api/auth/login',
        'api/auth/two-factor/challenge',
        'api/csrf-cookie',
        'sanctum/csrf-cookie',

        /*
         | Pairing exchange. Public by necessity — the Chrome extension calls it
         | from a chrome-extension:// origin with no Laravel session, so it cannot
         | go through the web stack at all.
         |
         | Verified rather than assumed: security lives inside
         | PairingController::exchange() — a five-minute TTL on hashed codes,
         | one-time use under a row lock, a per-IP limit of 10 attempts per five
         | minutes with audited misses, a generic invalid_pairing_code response
         | that never reveals which check failed, and a per-user token cap. The
         | code-minting half stays behind web/auth/2fa.fresh.
         */
        'api/platform/pairing/exchange',

        /*
         | Legacy v1 paths, kept during deprecation. Both are 308 permanent
         | redirects and nothing else: no logic, no data access, no state. 308
         | preserves method and body so a POST webhook survives the hop, and
         | Route::any() exists for the same reason. Authorization is enforced at
         | the module-scoped path each one redirects to.
         */
        'api/latest-code',
        'api/telegram/webhook',

        'api/health',
        'healthz',
        'up',

        // The SPA shell. Serves the frontend bundle; every piece of data it then
        // renders comes from the authenticated API routes above.
        '{any?}',

        /*
         | Laravel's local-disk serve/upload routes, registered because the
         | `local` disk sets `serve => true`.
         |
         | Both enforce a valid signed URL inside ServeFile/ReceiveFile — verified
         | in the framework source, not assumed — and abort 404 in production
         | otherwise, so an unsigned request reaches nothing.
         |
         | Recorded in the audit as OPS-6 (Medium) for a different reason: the
         | `local` root is storage/app/private, and `account_imports` lives at
         | storage/app/private/account-imports *inside* it. Setting
         | `serve => false` on the import disk therefore does not remove those
         | files from a served tree — the signature is what protects them, not the
         | disk flag. Not exploitable without the app key, but the layering reads
         | safer than it is.
         */
        'storage/{path}',
    ];

    /**
     * Middleware that establishes an authenticated identity.
     *
     * `RequireTokenAbility` belongs here: a bearer token carrying a specific
     * ability is an authenticated caller, just not a session-backed one. Leaving
     * it out made the token-guarded Starlink endpoints look unprotected.
     */
    private const AUTH_MIDDLEWARE = [
        'auth', 'auth:web', 'auth:sanctum',
        'Illuminate\Auth\Middleware\Authenticate',
        'App\Platform\Auth\Middleware\RequireTokenAbility',
    ];

    /** Middleware that proves the caller is a trusted external service. */
    private const SECRET_MIDDLEWARE = [
        'App\Modules\StarlinkHelper\Http\Middleware\TelegramWebhookSecret',
        'App\Modules\StarlinkIntake\Http\Middleware\IntakeWebhookSecret',
        'App\Modules\TelegramAccountLookup\Http\Middleware\AccountLookupWebhookSecret',
    ];

    public function test_every_state_changing_route_is_authenticated_or_secret_guarded(): void
    {
        $unprotected = [];

        foreach ($this->platformRoutes() as $route) {
            if (! $this->isStateChanging($route)) {
                continue;
            }
            if ($this->isPublic($route) || $this->hasAny($route, self::AUTH_MIDDLEWARE)
                || $this->hasAny($route, self::SECRET_MIDDLEWARE)) {
                continue;
            }

            $unprotected[] = $this->describe($route);
        }

        $this->assertSame(
            [],
            $unprotected,
            "state-changing routes with no authentication:\n  ".implode("\n  ", $unprotected),
        );
    }

    public function test_no_unclassified_public_route_exists(): void
    {
        // The guard that makes this file worth having. A new route with no auth
        // middleware and no entry in PUBLIC_URIS fails here, so the decision to
        // expose something has to be written down and reviewed.
        $unexpected = [];

        foreach ($this->platformRoutes() as $route) {
            if ($this->hasAny($route, self::AUTH_MIDDLEWARE) || $this->hasAny($route, self::SECRET_MIDDLEWARE)) {
                continue;
            }
            if ($this->isPublic($route)) {
                continue;
            }

            $unexpected[] = $this->describe($route);
        }

        $this->assertSame(
            [],
            $unexpected,
            "public routes not declared in PUBLIC_URIS:\n  ".implode("\n  ", $unexpected),
        );
    }

    public function test_destructive_routes_require_fresh_two_factor(): void
    {
        // DELETE is the clearest destructive signal available structurally. An
        // authenticated-but-stale session should not be able to remove anything.
        $missing = [];

        foreach ($this->platformRoutes() as $route) {
            if (! in_array('DELETE', $route->methods(), true)) {
                continue;
            }
            if ($this->isPublic($route) || $this->hasAny($route, self::SECRET_MIDDLEWARE)) {
                continue;
            }
            if ($this->isBearerOnlyDelete($route)) {
                continue;
            }

            if (! $this->requiresFreshTwoFactor($route)) {
                $missing[] = $this->describe($route);
            }
        }

        $this->assertSame(
            [],
            $missing,
            "destructive routes without fresh 2FA:\n  ".implode("\n  ", $missing),
        );
    }

    public function test_every_import_and_export_route_requires_authentication(): void
    {
        // Bulk data movement, singled out because it is the highest-value target
        // on the platform and the newest surface.
        $bare = [];

        foreach ($this->platformRoutes() as $route) {
            $uri = $route->uri();
            if (! str_contains($uri, 'import') && ! str_contains($uri, 'export')) {
                continue;
            }
            if (! $this->hasAny($route, self::AUTH_MIDDLEWARE)) {
                $bare[] = $this->describe($route);
            }
        }

        $this->assertSame([], $bare, "import/export routes without auth:\n  ".implode("\n  ", $bare));
    }

    public function test_smart_import_write_routes_sit_behind_fresh_two_factor(): void
    {
        // Preview and apply write or stage bulk change; the two reads do not, and
        // that split is deliberate so a preview stays inspectable after the
        // freshness window closes. Pinned here so neither half drifts.
        $expectations = [
            'api/accounts/smart-imports/preview' => true,
            'api/accounts/smart-imports/{reference}/apply' => true,
            'api/accounts/smart-imports/{reference}' => false,
            'api/accounts/smart-imports/{reference}/rows' => false,
        ];

        foreach ($this->platformRoutes() as $route) {
            $uri = $route->uri();
            if (! array_key_exists($uri, $expectations)) {
                continue;
            }

            $this->assertSame(
                $expectations[$uri],
                $this->requiresFreshTwoFactor($route),
                "fresh-2FA expectation changed for {$uri}",
            );
            $this->assertTrue($this->hasAny($route, self::AUTH_MIDDLEWARE), "{$uri} lost authentication");
        }
    }

    public function test_the_matrix_actually_examined_routes(): void
    {
        // A generated matrix that silently matches nothing passes every other test
        // in this file. This is the test that stops it being vacuous.
        $this->assertGreaterThan(
            100,
            count($this->platformRoutes()),
            'the route collection came back nearly empty — every other assertion here would be meaningless',
        );
    }

    // -- helpers ---------------------------------------------------------------

    /** @return list<Route> */
    private function platformRoutes(): array
    {
        $routes = [];

        foreach (RouteFacade::getRoutes() as $route) {
            $uri = $route->uri();

            // Third-party and framework-owned surfaces are not this matrix's
            // subject; ExcelLab is a separate module with its own guarantees.
            if (str_starts_with($uri, '_') || str_starts_with($uri, 'excel-lab')
                || str_starts_with($uri, 'api/excel-lab')) {
                continue;
            }

            $routes[] = $route;
        }

        return $routes;
    }

    private function isStateChanging(Route $route): bool
    {
        return array_intersect(['POST', 'PUT', 'PATCH', 'DELETE'], $route->methods()) !== [];
    }

    private function isPublic(Route $route): bool
    {
        return in_array($route->uri(), self::PUBLIC_URIS, true);
    }

    /**
     * Fully resolved middleware for a route.
     *
     * `gatherMiddleware()` returns the *declared* names — aliases like
     * `2fa.fresh:15` and group names — not the classes they resolve to. Matching
     * on those made correctly protected routes look bare, which is the failure
     * mode that matters here: a matrix that reports false positives gets
     * suppressed, and then it reports nothing at all.
     *
     * This is the same resolution `route:list` performs.
     *
     * @return list<string>
     */
    private function middlewareOf(Route $route): array
    {
        return array_values(array_map(
            static fn ($m): string => is_string($m) ? $m : (is_object($m) ? $m::class : ''),
            app(Router::class)->gatherRouteMiddleware($route),
        ));
    }

    /** @param list<string> $needles */
    private function hasAny(Route $route, array $needles): bool
    {
        foreach ($this->middlewareOf($route) as $middleware) {
            foreach ($needles as $needle) {
                if ($middleware === $needle || str_starts_with($middleware, $needle.':')) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * DELETE routes that have no session to be stale, listed one by one.
     *
     * The rule above is about a *session*: an authenticated-but-stale one must
     * not remove anything. `2fa.fresh:15` reads session state, so a bearer-only
     * route cannot satisfy it by construction — there is no session, and there
     * is no way for a browser extension to obtain one.
     *
     * Rather than let that become a blanket "bearer routes are exempt", each is
     * named here AND is verified below to actually be bearer-only: gated by
     * `token.ability:…,strict`, which is the mode that refuses an
     * already-resolved cookie-session user. Listing a route that is not
     * strictly gated does not exempt it.
     *
     * `starlink.api.billing.release` is the only entry today. It gives back a
     * ten-minute billing reservation the same client created seconds earlier —
     * the opposite of destructive. Refusing it would leave a mailbox slot held
     * for the full TTL every time Starlink rejects a contact.
     *
     * @var list<string>
     */
    private const BEARER_ONLY_DELETES = [
        'starlink.api.billing.release',
    ];

    private function isBearerOnlyDelete(Route $route): bool
    {
        if (! in_array((string) $route->getName(), self::BEARER_ONLY_DELETES, true)) {
            return false;
        }

        // The exemption is only real if the route is genuinely bearer-only.
        // Without `,strict` the middleware accepts an already-resolved user,
        // and a cookie session would reach it after all.
        foreach ($route->gatherMiddleware() as $middleware) {
            if (is_string($middleware)
                && str_starts_with($middleware, 'token.ability:')
                && str_ends_with($middleware, ',strict')) {
                return true;
            }
        }

        $this->fail(sprintf(
            '%s is listed as a bearer-only DELETE but is not gated by token.ability:…,strict',
            (string) $route->getName(),
        ));
    }

    private function requiresFreshTwoFactor(Route $route): bool
    {
        foreach ($this->middlewareOf($route) as $middleware) {
            if (str_contains($middleware, 'RequiresFreshTwoFactor')) {
                return true;
            }
        }

        return false;
    }

    private function describe(Route $route): string
    {
        return implode('|', array_diff($route->methods(), ['HEAD'])).' '.$route->uri();
    }
}
