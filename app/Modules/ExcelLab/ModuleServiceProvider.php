<?php

declare(strict_types=1);

namespace App\Modules\ExcelLab;

use App\Modules\ExcelLab\Console\PruneExcelLabCommand;
use App\Modules\ExcelLab\Services\ExcelJobService;
use App\Modules\ExcelLab\Services\Formats\BulkPriceUpdateV1\BulkPriceUpdateV1Format;
use App\Modules\ExcelLab\Services\Formats\BulkPriceUpdateV1\BulkPriceUpdateV1Template;
use App\Modules\ExcelLab\Services\Formats\FormatRegistry;
use App\Modules\ExcelLab\Services\Formats\InventoryUpdateV1\InventoryUpdateV1Format;
use App\Modules\ExcelLab\Services\Storage\ExcelStorage;
use App\Modules\ExcelLab\Services\Workbook\Contracts\WorkbookInspectorContract;
use App\Modules\ExcelLab\Services\Workbook\Contracts\WorkbookReaderContract;
use App\Modules\ExcelLab\Services\Workbook\Contracts\WorkbookVerifierContract;
use App\Modules\ExcelLab\Services\Workbook\Contracts\WorkbookWriterContract;
use App\Modules\ExcelLab\Services\Templates\TemplateRegistry;
use App\Modules\ExcelLab\Services\Templates\WorkbookFingerprinter;
use App\Modules\ExcelLab\Services\Workbook\PhpSpreadsheet\PhpSpreadsheetInspector;
use App\Modules\ExcelLab\Services\Workbook\PhpSpreadsheet\PhpSpreadsheetReader;
use App\Modules\ExcelLab\Services\Workbook\PhpSpreadsheet\PhpSpreadsheetVerifier;
use App\Modules\ExcelLab\Services\Workbook\PhpSpreadsheet\PhpSpreadsheetWriter;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

/**
 * Excel Lab module provider. Owns:
 *   - DI bindings (services, format registry, workbook contracts).
 *   - Module-specific rate limiters.
 *   - excel_lab.* config merge.
 *   - PruneExcelLabCommand registration when running in console.
 *
 * The workbook contracts are bound to PhpSpreadsheet concrete classes
 * here. Swapping in an out-of-process runtime (e.g. a Python sub-process
 * worker) later is a binding change at this seam — not a rewrite of
 * ProcessExcelJob or any Format. The boundary is policed by
 * ProcessingBoundaryTest.
 */
final class ModuleServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/config/excel_lab.php', 'excel_lab');

        $this->app->singleton(FormatRegistry::class, function () {
            $registry = new FormatRegistry();
            $registry->register(new InventoryUpdateV1Format());
            $registry->register(new BulkPriceUpdateV1Format());
            return $registry;
        });

        $this->app->singleton(ExcelStorage::class, fn () => new ExcelStorage());

        $this->app->singleton(WorkbookReaderContract::class, PhpSpreadsheetReader::class);
        $this->app->singleton(WorkbookWriterContract::class, PhpSpreadsheetWriter::class);
        $this->app->singleton(WorkbookVerifierContract::class, PhpSpreadsheetVerifier::class);
        $this->app->singleton(WorkbookInspectorContract::class, PhpSpreadsheetInspector::class);

        // Template foundation. inventory-update-v1 still hardcodes its
        // geometry inline (kept as the stable reference implementation);
        // bulk-price-update-v1 is the first template-driven format.
        // Future tools register their templates here at boot.
        $this->app->singleton(TemplateRegistry::class, function () {
            $registry = new TemplateRegistry();
            $registry->register(new BulkPriceUpdateV1Template());
            return $registry;
        });
        $this->app->singleton(WorkbookFingerprinter::class, fn () => new WorkbookFingerprinter());

        $this->app->singleton(ExcelJobService::class);
    }

    public function boot(): void
    {
        // Per-user budgets. Keys are namespaced so multiple modules can
        // coexist without colliding on the underlying cache store.
        RateLimiter::for('excel-lab-upload', function (Request $request) {
            $perHour = (int) config('excel_lab.rate_limit.upload_per_hour', 10);
            $key     = $request->user()?->getAuthIdentifier() ?: $request->ip();
            return Limit::perHour($perHour)->by('excel-lab-upload:' . $key);
        });

        RateLimiter::for('excel-lab-poll', function (Request $request) {
            $perMinute = (int) config('excel_lab.rate_limit.poll_per_minute', 60);
            $key       = $request->user()?->getAuthIdentifier() ?: $request->ip();
            return Limit::perMinute($perMinute)->by('excel-lab-poll:' . $key);
        });

        RateLimiter::for('excel-lab-download', function (Request $request) {
            $perHour = (int) config('excel_lab.rate_limit.download_per_hour', 20);
            $key     = $request->user()?->getAuthIdentifier() ?: $request->ip();
            return Limit::perHour($perHour)->by('excel-lab-download:' . $key);
        });

        RateLimiter::for('excel-lab-admin', function (Request $request) {
            $perMinute = (int) config('excel_lab.rate_limit.admin_per_minute', 30);
            $key       = $request->user()?->getAuthIdentifier() ?: $request->ip();
            return Limit::perMinute($perMinute)->by('excel-lab-admin:' . $key);
        });

        if ($this->app->runningInConsole()) {
            $this->commands([
                PruneExcelLabCommand::class,
            ]);
        }
    }
}
