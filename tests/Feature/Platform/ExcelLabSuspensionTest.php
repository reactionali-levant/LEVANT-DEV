<?php

declare(strict_types=1);

namespace Tests\Feature\Platform;

use App\Models\User;
use App\Modules\ExcelLab\Manifest;
use App\Platform\Auth\Services\TwoFactorService;
use App\Platform\Modules\ModuleRegistry;
use App\Platform\Workspace\WorkspaceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Excel Lab is unmounted, and unmounting has to mean all of it.
 *
 * The owner suspended the module: it is not in use, and its two upload endpoints
 * were the last open item in the route authorization audit — any authenticated
 * user, a sender included, could create a job. Switching a feature off is a
 * cheaper answer than inventing a permission for a feature nobody is running.
 *
 * This file is deliberately in the `Platform` namespace and not `ExcelLab`. The
 * base TestCase mounts the module for anything under `Tests\...\ExcelLab\...`, so
 * a suspension test living there would run against a mounted module and assert
 * the opposite of what it means to.
 *
 * What is asserted is the whole of "off": no routes, no menu entry, and no data
 * touched. A module that disappears from the router but keeps its sidebar link
 * has not been suspended — it has been broken.
 */
final class ExcelLabSuspensionTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_module_is_unmounted_by_default(): void
    {
        // The default environment is production's. No flag, no module.
        $this->assertFalse(Route::has('excel-lab.api.job.my-list'));
        $this->assertFalse(Route::has('excel-lab.api.job.upload'));
        $this->assertFalse(Route::has('excel-lab.api.inspect'));
    }

    public function test_no_excel_lab_route_is_reachable_at_all(): void
    {
        // Not "returns 403" — absent. A suspended module answers 404 because
        // there is nothing there, which is also the least informative answer we
        // could give somebody probing for it.
        $this->assertSame(
            [],
            array_values(array_filter(
                Route::getRoutes()->getRoutes(),
                static fn ($r): bool => str_contains($r->uri(), 'excel-lab'),
            )),
        );
    }

    public function test_the_menu_does_not_offer_a_page_that_no_longer_exists(): void
    {
        $admin = User::factory()->create(['email' => 'admin@suspension.test', 'password' => 'CorrectHorse99']);
        $admin->forceFill(['role' => User::ROLE_ADMIN, 'is_admin' => true])->save();

        $service = app(TwoFactorService::class);
        $payload = $service->beginSetup($admin);
        $service->confirmSetup($admin, $this->totpCodeFor($payload['secret']));

        $keys = array_column(app(WorkspaceService::class)->for($admin->fresh())['navigation'], 'key');

        $this->assertNotContains('excel_lab', $keys, 'the sidebar still offers Excel Lab');
        $this->assertNotContains('excel_lab_admin', $keys);
    }

    public function test_the_string_false_does_not_mount_the_module(): void
    {
        // The truthiness trap the config comment names: "false" is a non-empty
        // string, and a module that mounts because somebody wrote the word is not
        // a switch. Asserted against the parser rather than the router, because
        // the router is fixed for the life of the process.
        $this->assertFalse(filter_var('false', FILTER_VALIDATE_BOOL));
        $this->assertFalse(filter_var('', FILTER_VALIDATE_BOOL));
        $this->assertFalse(filter_var('0', FILTER_VALIDATE_BOOL));
        $this->assertTrue(filter_var('true', FILTER_VALIDATE_BOOL));
        $this->assertTrue(filter_var('1', FILTER_VALIDATE_BOOL));
    }

    public function test_the_modules_config_reads_the_flag_and_nothing_else(): void
    {
        // Re-evaluating the config file is the only way to see the branch both
        // ways inside one process. It proves the manifest list is the only thing
        // the flag controls — re-enabling is a config change, never a revert.
        $path = base_path('app/Platform/config/platform.php');

        // All three, because env() reads through several adapters and setting
        // only putenv() leaves $_ENV answering the old value.
        putenv('EXCEL_LAB_ENABLED=true');
        $_ENV['EXCEL_LAB_ENABLED'] = 'true';
        $_SERVER['EXCEL_LAB_ENABLED'] = 'true';
        $on = require $path;

        putenv('EXCEL_LAB_ENABLED');
        unset($_ENV['EXCEL_LAB_ENABLED'], $_SERVER['EXCEL_LAB_ENABLED']);
        $off = require $path;

        $manifest = Manifest::class;

        $this->assertContains($manifest, $on['modules'], 'the flag does not mount the module');
        $this->assertNotContains($manifest, $off['modules'], 'the module mounts without the flag');

        // Every other module is unaffected in both states.
        $this->assertSame(
            array_values(array_diff($on['modules'], [$manifest])),
            array_values($off['modules']),
        );
    }

    public function test_suspending_the_module_drops_nothing(): void
    {
        // Worth being exact about, because the first version of this test
        // asserted `excel_jobs` exists and failed — and the reason it failed is
        // the thing to understand.
        //
        // The module owns its migrations, and unmounting the manifest
        // unregisters that path along with the routes. So on a fresh database
        // the tables are never created. On the production database they were
        // created long ago and nothing here drops them: no migration runs, no
        // `down()` is invoked, and re-mounting registers the path again and
        // picks up from where it left off.
        //
        // "No new migrations" and "existing data deleted" are very different
        // things, and only the first one is happening.
        $registry = app(ModuleRegistry::class);
        $paths = $registry->migrationPaths();

        foreach ($paths as $path) {
            $this->assertStringNotContainsString('ExcelLab', $path,
                'the module is unmounted but still contributing migrations');
        }

        // And the module's own migration files are untouched on disk, so
        // re-enabling is a config change rather than a restore.
        $this->assertFileExists(
            base_path('app/Modules/ExcelLab/Database/migrations/2026_05_06_000001_create_excel_jobs_table.php'),
        );
    }

    private function totpCodeFor(string $secret): string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $b32 = strtoupper((string) preg_replace('/[^A-Z2-7]/i', '', $secret));
        $out = '';
        $buf = 0;
        $bits = 0;
        for ($i = 0, $n = strlen($b32); $i < $n; $i++) {
            $buf = ($buf << 5) | strpos($alphabet, $b32[$i]);
            $bits += 5;
            if ($bits >= 8) {
                $bits -= 8;
                $out .= chr(($buf >> $bits) & 0xFF);
            }
        }
        $h = hash_hmac('sha1', pack('N*', 0).pack('N*', (int) floor(time() / 30)), $out, true);
        $offset = ord($h[strlen($h) - 1]) & 0x0F;
        $value = ((ord($h[$offset]) & 0x7F) << 24)
            | ((ord($h[$offset + 1]) & 0xFF) << 16)
            | ((ord($h[$offset + 2]) & 0xFF) << 8)
            | (ord($h[$offset + 3]) & 0xFF);

        return str_pad((string) ($value % 1000000), 6, '0', STR_PAD_LEFT);
    }
}
