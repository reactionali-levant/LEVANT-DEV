<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/**
 * `php artisan route:cache` is run on every production deploy. If a route
 * we own becomes uncacheable (e.g. a closure that references a non-
 * serializable variable), this test fails before the deploy does.
 *
 * Laravel 13's own framework closures (the `/up` health endpoint, storage
 * symlink routes) DO serialize correctly via Opis Closure — we don't ban
 * closures globally; we only assert the whole route table caches cleanly.
 */
class RouteCacheCompatibilityTest extends TestCase
{
    public function test_route_cache_command_succeeds(): void
    {
        $exitCode = Artisan::call('route:cache');
        Artisan::call('route:clear');  // restore state for the rest of the suite

        $this->assertSame(
            0,
            $exitCode,
            'php artisan route:cache must succeed for production deploys.',
        );
    }
}
