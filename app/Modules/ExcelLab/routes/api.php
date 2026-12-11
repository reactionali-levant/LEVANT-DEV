<?php

declare(strict_types=1);

use App\Modules\ExcelLab\Http\Controllers\Admin\JobAdminListController;
use App\Modules\ExcelLab\Http\Controllers\Admin\JobUnverifiedDownloadController;
use App\Modules\ExcelLab\Http\Controllers\HealthController;
use App\Modules\ExcelLab\Http\Controllers\InspectionUploadController;
use App\Modules\ExcelLab\Http\Controllers\JobCancelController;
use App\Modules\ExcelLab\Http\Controllers\JobConfirmController;
use App\Modules\ExcelLab\Http\Controllers\JobDownloadController;
use App\Modules\ExcelLab\Http\Controllers\JobInspectionController;
use App\Modules\ExcelLab\Http\Controllers\JobMyListController;
use App\Modules\ExcelLab\Http\Controllers\JobOutcomesController;
use App\Modules\ExcelLab\Http\Controllers\JobPreviewController;
use App\Modules\ExcelLab\Http\Controllers\JobStatusController;
use App\Modules\ExcelLab\Http\Controllers\JobUploadController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Excel Lab module — API routes
|--------------------------------------------------------------------------
*/

$uuidRegex = '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}';

Route::middleware(['auth', '2fa.verified'])->group(function () use ($uuidRegex): void {
    Route::get('/health', HealthController::class)
        ->name('excel-lab.api.health');

    Route::middleware('throttle:excel-lab-poll')->group(function () use ($uuidRegex): void {
        Route::get('/jobs', JobMyListController::class)
            ->name('excel-lab.api.job.my-list');

        Route::get('/jobs/{uuid}', JobStatusController::class)
            ->where('uuid', $uuidRegex)
            ->name('excel-lab.api.job.status');

        Route::get('/jobs/{uuid}/preview', JobPreviewController::class)
            ->where('uuid', $uuidRegex)
            ->name('excel-lab.api.job.preview');

        Route::get('/jobs/{uuid}/outcomes', JobOutcomesController::class)
            ->where('uuid', $uuidRegex)
            ->name('excel-lab.api.job.outcomes');

        Route::get('/jobs/{uuid}/inspection', JobInspectionController::class)
            ->where('uuid', $uuidRegex)
            ->name('excel-lab.api.job.inspection');
    });

    Route::middleware('2fa.fresh:15')->group(function () use ($uuidRegex): void {
        Route::post('/jobs', JobUploadController::class)
            ->middleware('throttle:excel-lab-upload')
            ->name('excel-lab.api.job.upload');

        Route::post('/inspect', InspectionUploadController::class)
            ->middleware('throttle:excel-lab-upload')
            ->name('excel-lab.api.inspect');

        Route::post('/jobs/{uuid}/confirm', JobConfirmController::class)
            ->where('uuid', $uuidRegex)
            ->middleware('throttle:excel-lab-upload')
            ->name('excel-lab.api.job.confirm');

        Route::post('/jobs/{uuid}/cancel', JobCancelController::class)
            ->where('uuid', $uuidRegex)
            ->middleware('throttle:excel-lab-upload')
            ->name('excel-lab.api.job.cancel');

        Route::get('/jobs/{uuid}/download', JobDownloadController::class)
            ->where('uuid', $uuidRegex)
            ->middleware('throttle:excel-lab-download')
            ->name('excel-lab.api.job.download');
    });

    // -- Admin scope -----------------------------------------------------------
    // Cross-user reads are admin-only. Every traversal still emits a
    // cross_user audit row via the controllers themselves.
    Route::prefix('admin')
        ->middleware(['admin', 'throttle:excel-lab-admin'])
        ->group(function () use ($uuidRegex): void {
            Route::get('/jobs', JobAdminListController::class)
                ->name('excel-lab.api.admin.jobs.index');

            Route::get('/jobs/{uuid}/unverified-download', JobUnverifiedDownloadController::class)
                ->where('uuid', $uuidRegex)
                ->middleware('2fa.fresh:15')
                ->name('excel-lab.api.admin.jobs.unverified-download');
        });
});
