<?php

declare(strict_types=1);

use App\Modules\StarlinkIntake\Http\Controllers\IntakeWebhookController;
use App\Modules\StarlinkIntake\Http\Middleware\IntakeWebhookSecret;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Starlink Intake module — API routes
|--------------------------------------------------------------------------
|
| Mounted at /api/starlink-intake/* by the Platform's ModuleRegistry.
|
*/

Route::middleware([IntakeWebhookSecret::class])
    ->post('/telegram/webhook', [IntakeWebhookController::class, 'handle'])
    ->name('starlink-intake.api.telegram.webhook');
