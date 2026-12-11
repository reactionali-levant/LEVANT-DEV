<?php

declare(strict_types=1);

use App\Modules\StarlinkHelper\Http\Controllers\LegacyV1RedirectController;
use App\Platform\Tokens\Controllers\PairingController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Global API routes (api middleware group)
|--------------------------------------------------------------------------
|
| Module-specific routes mount themselves at /api/{module-key}/* via the
| ModuleRegistry. Platform-level cookie-session endpoints live in
| routes/web.php under the /api/platform/* prefix so they get the `web`
| middleware (sessions, CSRF, cookies).
|
| The redirects further down preserve backward compatibility for v1
| Starlink endpoints during the deprecation period. They are class-based
| so `route:cache` can serialize them (closures cannot).
|
*/

/*
|--------------------------------------------------------------------------
| Pairing — exchange (extension entry point)
|--------------------------------------------------------------------------
|
| The Chrome extension calls this from a chrome-extension:// origin without
| a Laravel session, so the route must NOT go through the web middleware
| stack (cookies / session / CSRF). It lives here so it inherits only the
| `api` group: Sanctum stateful resolution + JSON exception handling, no
| session, no CSRF token required.
|
| Security is enforced inside PairingController::exchange():
|   - 5-minute TTL on hashed pairing codes (PairingService::TTL_SECONDS)
|   - one-time use under DB row lock
|   - per-IP rate limit (10 attempts / 5 min) with audited misses
|   - generic invalid_pairing_code response — never reveals which case hit
|   - per-user paired-token cap (PairingService::MAX_TOKENS_PER_USER)
|
| `start` (which mints the code) stays under web/auth/2fa.fresh in
| routes/web.php; only the public exchange leg is here.
*/
Route::post('/platform/pairing/exchange', [PairingController::class, 'exchange'])
    ->name('platform.api.pairing.exchange');

/*
|--------------------------------------------------------------------------
| Legacy v1 redirects
|--------------------------------------------------------------------------
*/
Route::any('/latest-code',      [LegacyV1RedirectController::class, 'latestCode'])
    ->name('legacy.starlink.latest-code');

Route::any('/telegram/webhook', [LegacyV1RedirectController::class, 'telegramWebhook'])
    ->name('legacy.starlink.telegram.webhook');
