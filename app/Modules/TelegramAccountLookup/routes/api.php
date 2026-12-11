<?php

declare(strict_types=1);

use App\Modules\TelegramAccountLookup\Http\Controllers\AccountLookupWebhookController;
use App\Modules\TelegramAccountLookup\Http\Controllers\Admin\LookupAuditController;
use App\Modules\TelegramAccountLookup\Http\Controllers\Admin\LookupUserController;
use App\Modules\TelegramAccountLookup\Http\Middleware\AccountLookupWebhookSecret;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Account-lookup bot — API routes (mounted at /api/telegram-account-lookup/*)
|--------------------------------------------------------------------------
|
| The webhook is a different URL, guarded by a different secret, from the
| Starlink Intake webhook at /api/starlink-intake/telegram/webhook. Neither
| route can serve the other's bot, and an invalid update on one cannot reach
| the other's handler.
|
| Admin routes are session-authenticated like the rest of the SPA. Changing a
| user's Telegram identity additionally needs fresh 2FA.
|
*/

Route::middleware([
    AccountLookupWebhookSecret::class,
    // Coarse per-IP floor under the per-chat limit in the bot service. Telegram
    // itself stays well below this; a flood is someone else.
    'throttle:'.(int) config('telegram_account_lookup.webhook.throttle_per_minute', 120).',1',
])
    ->post('/webhook', [AccountLookupWebhookController::class, 'handle'])
    ->name('telegram-account-lookup.api.webhook');

Route::middleware(['auth', '2fa.verified', 'admin'])->group(function (): void {
    Route::get('/admin/users', [LookupUserController::class, 'index'])
        ->name('telegram-account-lookup.api.admin.users.index');

    Route::get('/admin/audit', [LookupAuditController::class, 'index'])
        ->name('telegram-account-lookup.api.admin.audit');

    // Identity changes: fresh 2FA, because binding a chat to an employee is
    // what decides whose scope that chat speaks with.
    Route::middleware(['2fa.fresh:15'])->group(function (): void {
        Route::post('/admin/users/{id}/telegram', [LookupUserController::class, 'link'])
            ->whereNumber('id')->name('telegram-account-lookup.api.admin.users.link');

        Route::delete('/admin/users/{id}/telegram', [LookupUserController::class, 'unlink'])
            ->whereNumber('id')->name('telegram-account-lookup.api.admin.users.unlink');
    });
});
