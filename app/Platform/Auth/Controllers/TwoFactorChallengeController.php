<?php

declare(strict_types=1);

namespace App\Platform\Auth\Controllers;

use App\Http\Controllers\Controller;
use App\Platform\Audit\AuditLogger;
use App\Platform\Auth\Services\TwoFactorService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

/**
 *  POST /api/platform/2fa/challenge { type: 'totp' | 'recovery', code: '...' }
 *
 * Promotes a half-authenticated session (`2fa_pending`) to a fully
 * verified one (`2fa_verified_at` set). On success the SPA navigates to
 * the dashboard.
 *
 * ## Throttling is keyed on the USER, never on the client address
 *
 * The key used to be `2fa-challenge|<uid>|<ip>`. Combined with
 * `trustProxies`, `$request->ip()` is whatever the caller's own
 * `X-Forwarded-For` header says, so changing one header produced a brand-new
 * bucket with a full budget — an unlimited oracle against a six-digit secret,
 * for anybody who already had the password. The IP was the only variable part
 * of the key and it was attacker-supplied.
 *
 * Two counters now, both keyed on the user id alone:
 *
 *  - a short window (5 per 5 minutes) that absorbs fat fingers, and
 *  - an absolute ceiling (30 per 12 hours) because the short window decays,
 *    and an attacker willing to wait it out otherwise recovers a fresh budget
 *    forever. At 60 guesses a day a 1,000,000-code space takes decades.
 *
 * Neither locks anybody out permanently — both decay, and recovery codes exist
 * precisely for "I lost my phone".
 *
 * An IP dimension may be ADDED here later, but never as a substitute: a key an
 * attacker can vary is not a bound, and while proxies are wildcard-trusted an
 * IP bucket is also a way to lock out whoever really sits behind that address.
 */
class TwoFactorChallengeController extends Controller
{
    private const ATTEMPTS = 5;

    private const DECAY_SEC = 60 * 5;

    /**
     * The absolute ceiling, and its decay.
     *
     * Public because the regression test asserts the bound rather than a
     * number copied into two places.
     */
    public const HARD_ATTEMPTS = 30;

    public const HARD_DECAY_SEC = 60 * 60 * 12;

    public function __construct(
        private readonly TwoFactorService $twoFactor,
        private readonly AuditLogger $audit,
    ) {}

    public function verify(Request $request): JsonResponse
    {
        $user = $request->user();

        // Already verified for this session → idempotent success.
        if ($request->session()->get('2fa_verified_at')) {
            return response()->json(['ok' => true]);
        }

        if (! $this->twoFactor->isEnrolled($user)) {
            return response()->json([
                'message' => __('auth.2fa.not_enrolled'),
                'code' => 'not_enrolled',
            ], 409);
        }

        // No IP in either key. See the class docblock.
        $key = '2fa-challenge|'.$user->id;
        $hardKey = '2fa-challenge-hard|'.$user->id;

        foreach ([[$key, self::ATTEMPTS], [$hardKey, self::HARD_ATTEMPTS]] as [$bucket, $limit]) {
            if (RateLimiter::tooManyAttempts($bucket, $limit)) {
                return response()->json([
                    'message' => __('auth.2fa.throttled', ['seconds' => RateLimiter::availableIn($bucket)]),
                    'code' => 'throttled',
                ], 429);
            }
        }

        $data = $request->validate([
            'type' => ['required', 'in:totp,recovery'],
            'code' => ['required', 'string', 'max:32'],
        ]);

        $ok = $data['type'] === 'recovery'
            ? $this->twoFactor->verifyRecoveryCode($user, $data['code'])
            : $this->twoFactor->verifyTotp($user, $data['code']);

        if (! $ok) {
            RateLimiter::hit($key, self::DECAY_SEC);
            RateLimiter::hit($hardKey, self::HARD_DECAY_SEC);
            $this->audit->denied('platform', '2fa.fail', $user, ['type' => $data['type']]);

            return response()->json([
                'message' => __('auth.2fa.invalid_code'),
                'code' => 'invalid_code',
            ], 422);
        }

        /*
         * Only the short window is cleared on success.
         *
         * The ceiling deliberately survives: an attacker who guesses correctly
         * on attempt 29 must not be handed a fresh 30, and a legitimate user
         * never approaches it.
         */
        RateLimiter::clear($key);
        $request->session()->put('2fa_verified_at', now()->timestamp);
        $request->session()->forget('2fa_pending');

        $action = $data['type'] === 'recovery' ? '2fa.recovery.used' : '2fa.success';
        $this->audit->success('platform', $action, $user);

        return response()->json([
            'ok' => true,
            // Lets the UI nudge the user to regenerate recovery codes if they're running low.
            'recovery_codes_remaining' => $this->twoFactor->unusedRecoveryCodeCount($user),
        ]);
    }
}
