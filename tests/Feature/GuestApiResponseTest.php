<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\TestCase;

/**
 * Regression — Laravel's default Authenticate middleware redirects
 * unauthenticated guests to `route('login')` for non-JSON requests.
 * This codebase has no `login` named route (the SPA serves /login via
 * the catch-all), so a curl probe of any /api/* path without
 * `Accept: application/json` blew up with `RouteNotFoundException` →
 * 500 instead of the expected 401.
 *
 * Caught in production after the Excel Lab deploy; bootstrap/app.php
 * now overrides `redirectGuestsTo` to return null for /api/* paths
 * (forcing 401 JSON) and a literal `/login` path otherwise.
 *
 * Tests below intentionally use `->get()` (NOT `->getJson()`), and
 * pin the JSON content type, to mimic a plain `curl` request.
 */
class GuestApiResponseTest extends TestCase
{
    public function test_a_module_api_route_returns_401_json_for_unauth_curl(): void
    {
        // Was /api/excel-lab/health until that module was unmounted. The subject
        // here is the API group's 401 shape, not Excel Lab — the route was only
        // ever an example, and the example has to be one that exists.
        $response = $this->get('/api/platform/workspace');

        $response->assertStatus(401);
        $this->assertSame('application/json', $response->headers->get('Content-Type'));
    }

    public function test_platform_me_returns_401_json_for_unauth_curl(): void
    {
        $response = $this->get('/api/platform/me');

        $response->assertStatus(401);
        $this->assertSame('application/json', $response->headers->get('Content-Type'));
    }

    public function test_browser_path_still_serves_the_spa_shell(): void
    {
        // /dashboard is auth-gated client-side. The SERVER serves the
        // SPA shell for any non-/api/, non-/sanctum/, non-/healthz path
        // — that's the existing catch-all behavior and must keep working.
        $this->get('/dashboard')->assertOk()->assertSee('id="app"', false);
    }
}
