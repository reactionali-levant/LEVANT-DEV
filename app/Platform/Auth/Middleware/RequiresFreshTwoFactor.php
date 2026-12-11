<?php

declare(strict_types=1);

namespace App\Platform\Auth\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Gate: 2FA must have been verified within the last $minutes minutes.
 * Used for sensitive actions: extension pairing, token issuance,
 * Telegram link, role changes, audit-log viewing.
 *
 *   Route::middleware('2fa.fresh:15')->...
 *
 * Returns 403 with code `2fa_fresh_required` so the SPA can re-prompt
 * for a TOTP code without forcing a full re-login.
 */
class RequiresFreshTwoFactor
{
    public function handle(Request $request, Closure $next, int|string $minutes = 15): Response
    {
        $minutes = (int) $minutes;
        $verifiedAt = (int) ($request->session()->get('2fa_verified_at') ?? 0);

        if ($verifiedAt === 0 || (time() - $verifiedAt) > ($minutes * 60)) {
            // Drop the verified marker so the SPA's challenge UI is consistent
            // with what the backend expects on the next request.
            $request->session()->forget('2fa_verified_at');
            return response()->json([
                'message' => __('auth.2fa.fresh_required', ['minutes' => $minutes]),
                'code'    => '2fa_fresh_required',
            ], 403);
        }

        return $next($request);
    }
}
