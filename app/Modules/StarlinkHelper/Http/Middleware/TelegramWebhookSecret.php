<?php

declare(strict_types=1);

namespace App\Modules\StarlinkHelper\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Validates the X-Telegram-Bot-Api-Secret-Token header that Telegram includes
 * on every webhook delivery when you set `secret_token` in setWebhook.
 *
 * Without this, anyone who learns the webhook URL could feed forged updates
 * to the bot. We compare in constant time to avoid trivial timing attacks.
 */
class TelegramWebhookSecret
{
    public function handle(Request $request, Closure $next): Response
    {
        $expected = (string) config('starlink_helper.telegram.webhook_secret', '');

        if ($expected === '') {
            // Misconfiguration: secret not set — refuse rather than accept anonymous updates.
            return response()->json(['ok' => false, 'message' => 'Webhook secret is not configured.'], 503);
        }

        $provided = (string) $request->header('X-Telegram-Bot-Api-Secret-Token', '');

        if (!hash_equals($expected, $provided)) {
            return response()->json(['ok' => false], 403);
        }

        return $next($request);
    }
}
