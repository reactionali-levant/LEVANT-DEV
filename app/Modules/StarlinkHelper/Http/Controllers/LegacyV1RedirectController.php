<?php

declare(strict_types=1);

namespace App\Modules\StarlinkHelper\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;

/**
 * Permanent (308) redirects from the v1 paths to the module-scoped paths.
 *
 * 308 is "permanent + preserve method/body", so the Telegram webhook (POST)
 * and the Chrome extension (POST) keep working without redeployment.
 *
 * These exist as a class (not a closure) so `php artisan route:cache` can
 * serialize them in production.
 */
class LegacyV1RedirectController extends Controller
{
    public function latestCode(): RedirectResponse
    {
        return redirect()->to('/api/starlink/latest-code', 308);
    }

    public function telegramWebhook(): RedirectResponse
    {
        return redirect()->to('/api/starlink/telegram/webhook', 308);
    }
}
