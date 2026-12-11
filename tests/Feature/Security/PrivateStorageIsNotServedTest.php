<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * The private `local` disk is never served over HTTP.
 *
 * With `serve` on, Laravel registered `GET` / `PUT storage/{path}` over
 * storage/app/private — invoices, imports, extension ZIPs — guarded by a URL
 * signature alone. Nothing issues temporary URLs, so the routes must not exist.
 */
final class PrivateStorageIsNotServedTest extends TestCase
{
    public function test_no_route_serves_or_accepts_files_on_the_local_disk(): void
    {
        // Control: route registration ran, so an absence below means something.
        $this->assertTrue(Route::has('platform.api.extensions.download'));

        $this->assertFalse(Route::has('storage.local'));
        $this->assertFalse(Route::has('storage.local.upload'));
        $this->assertFalse(config('filesystems.disks.local.serve'));
    }
}
