<?php

declare(strict_types=1);

namespace Tests\Feature\ExcelLab;

use App\Modules\ExcelLab\Console\PruneExcelLabCommand;
use App\Modules\ExcelLab\Manifest;
use App\Modules\ExcelLab\Services\Workbook\Contracts\WorkbookReaderContract;
use App\Modules\ExcelLab\Services\Workbook\Contracts\WorkbookVerifierContract;
use App\Modules\ExcelLab\Services\Workbook\Contracts\WorkbookWriterContract;
use App\Modules\ExcelLab\Services\Workbook\PhpSpreadsheet\PhpSpreadsheetReader;
use App\Modules\ExcelLab\Services\Workbook\PhpSpreadsheet\PhpSpreadsheetVerifier;
use App\Modules\ExcelLab\Services\Workbook\PhpSpreadsheet\PhpSpreadsheetWriter;
use App\Platform\Modules\ModuleRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Phase 0 sanity check: the module is registered, routes are mounted,
 * migrations created the tables, the contracts resolve to the
 * PhpSpreadsheet concrete classes, the prune command is registered, and
 * every rate limiter Excel Lab declares is bound.
 */
class FoundationBootTest extends TestCase
{
    use RefreshDatabase;

    public function test_module_is_registered_in_platform_registry(): void
    {
        /** @var ModuleRegistry $registry */
        $registry = $this->app->make(ModuleRegistry::class);
        $manifests = $registry->all();
        $this->assertArrayHasKey('excel-lab', $manifests, 'Excel Lab manifest must load via ModuleRegistry.');
        $this->assertInstanceOf(Manifest::class, $manifests['excel-lab']);
    }

    public function test_health_route_is_mounted(): void
    {
        // 401 (unauthenticated) proves the route exists and is auth-gated.
        $this->getJson('/api/excel-lab/health')->assertStatus(401);
    }

    public function test_migrations_created_excel_jobs_and_outcomes_tables(): void
    {
        $this->assertTrue(Schema::hasTable('excel_jobs'));
        $this->assertTrue(Schema::hasTable('excel_job_outcomes'));

        // Spot-check: the state-bearing columns must exist.
        foreach (['uuid', 'state', 'output_expires_at', 'input_retain_until'] as $col) {
            $this->assertTrue(
                Schema::hasColumn('excel_jobs', $col),
                "excel_jobs.$col must exist",
            );
        }
    }

    public function test_workbook_contracts_bind_to_phpspreadsheet_concretes(): void
    {
        $this->assertInstanceOf(PhpSpreadsheetReader::class,   $this->app->make(WorkbookReaderContract::class));
        $this->assertInstanceOf(PhpSpreadsheetWriter::class,   $this->app->make(WorkbookWriterContract::class));
        $this->assertInstanceOf(PhpSpreadsheetVerifier::class, $this->app->make(WorkbookVerifierContract::class));
    }

    public function test_prune_command_is_registered(): void
    {
        $registered = Artisan::all();
        $this->assertArrayHasKey('excel-lab:prune', $registered);
        $this->assertInstanceOf(PruneExcelLabCommand::class, $registered['excel-lab:prune']);
    }

    /**
     * Suspended, Excel Lab's migrations are unmounted, so a fresh server has no
     * job table — and the hourly prune, which is scheduled regardless, failed
     * on every run there. It now says so and succeeds.
     */
    public function test_prune_succeeds_where_the_module_never_created_its_tables(): void
    {
        Schema::disableForeignKeyConstraints();
        Schema::drop('excel_job_outcomes');
        Schema::drop('excel_jobs');
        Schema::enableForeignKeyConstraints();

        $this->artisan('excel-lab:prune')
            ->expectsOutputToContain('nothing to prune')
            ->assertSuccessful();
    }

    public function test_rate_limiters_are_declared(): void
    {
        foreach (['excel-lab-upload', 'excel-lab-poll', 'excel-lab-download', 'excel-lab-admin'] as $name) {
            $this->assertNotNull(
                RateLimiter::limiter($name),
                "RateLimiter::for('$name', ...) must be declared in ModuleServiceProvider::boot().",
            );
        }
    }
}
