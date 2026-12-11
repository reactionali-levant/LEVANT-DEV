<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Validates X-Telegram-Bot-Api-Secret-Token for the intake bot against
 * starlink_intake.webhook_secret. FAIL-CLOSED: an unset secret rejects every
 * request rather than leaving the webhook open to the public.
 */
final class IntakeWebhookSecret
{
    public function handle(Request $request, Closure $next): Response
    {
        $expected = (string) config('starlink_intake.webhook_secret', '');
        if ($expected === '') {
            return response()->json(['ok' => false, 'message' => 'Webhook secret is not configured.'], 503);
        }

        $provided = (string) $request->header('X-Telegram-Bot-Api-Secret-Token', '');
        if (!hash_equals($expected, $provided)) {
            return response()->json(['ok' => false], 403);
        }

        return $next($request);
    }
}
