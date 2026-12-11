<?php

declare(strict_types=1);

namespace App\Modules\TelegramAccountLookup\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Transport guard for the lookup webhook: its own secret, its own body cap.
 *
 * The secret is compared in constant time. An unset secret refuses every
 * request rather than accepting anonymous updates — a misconfigured webhook
 * that answers is worse than one that does not.
 *
 * A rejected request here is not Telegram, so a non-2xx cannot cause a retry
 * storm from Telegram; the only thing being told "no" is whoever forged it.
 */
final class AccountLookupWebhookSecret
{
    public function handle(Request $request, Closure $next): Response
    {
        $expected = (string) config('telegram_account_lookup.webhook_secret', '');
        if ($expected === '') {
            Log::warning('telegram_lookup.webhook.secret_not_configured');

            return response()->json(['ok' => false], 503);
        }

        $provided = (string) $request->header('X-Telegram-Bot-Api-Secret-Token', '');
        if (! hash_equals($expected, $provided)) {
            // Log the fact, never the value — not the provided one either, since
            // a near-miss is still someone's guess at our secret.
            Log::warning('telegram_lookup.webhook.secret_rejected', [
                'secret_present' => $provided !== '',
                'ip' => $request->ip(),
            ]);

            return response()->json(['ok' => false], 403);
        }

        $max = (int) config('telegram_account_lookup.webhook.max_body_bytes', 65536);
        $length = (int) $request->server('CONTENT_LENGTH', '0');
        if ($length > $max || strlen((string) $request->getContent()) > $max) {
            Log::warning('telegram_lookup.webhook.body_too_large', ['declared_bytes' => $length]);

            return response()->json(['ok' => false], 413);
        }

        return $next($request);
    }
}
