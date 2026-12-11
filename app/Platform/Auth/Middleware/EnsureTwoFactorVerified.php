<?php

declare(strict_types=1);

namespace App\Platform\Auth\Middleware;

use App\Platform\Auth\Services\TwoFactorService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Gate: the session must have passed the 2FA challenge.
 *
 *  - Returns 403 with code `2fa_required`        → SPA shows challenge page.
 *  - Returns 403 with code `2fa_setup_required`  → SPA shows setup page.
 *
 * NOT applied to /api/platform/login, /me, /2fa/*, /logout — those are
 * the routes the SPA uses to reach a fully-verified state.
 */
class EnsureTwoFactorVerified
{
    public function __construct(private readonly TwoFactorService $twoFactor) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (!$user) {
            return response()->json([
                'message' => __('auth.unauthenticated'),
                'code'    => 'unauthenticated',
            ], 401);
        }

        // If an admin disabled this user mid-session, kill the session so
        // they immediately drop back to login on next request. We don't
        // delete tokens here — admin disable already revoked them.
        if ($user->isDisabled()) {
            \Illuminate\Support\Facades\Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
            return response()->json([
                'message' => __('auth.account_disabled'),
                'code'    => 'account_disabled',
            ], 401);
        }

        if (!$this->twoFactor->isEnrolled($user)) {
            return response()->json([
                'message' => __('auth.2fa.setup_required'),
                'code'    => '2fa_setup_required',
            ], 403);
        }

        if (!$request->session()->get('2fa_verified_at')) {
            return response()->json([
                'message' => __('auth.2fa.required'),
                'code'    => '2fa_required',
            ], 403);
        }

        return $next($request);
    }
}
