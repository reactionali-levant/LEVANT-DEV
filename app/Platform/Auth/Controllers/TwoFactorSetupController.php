<?php

declare(strict_types=1);

namespace App\Platform\Auth\Controllers;

use App\Http\Controllers\Controller;
use App\Platform\Audit\AuditLogger;
use App\Platform\Auth\Services\SessionEvictor;
use App\Platform\Auth\Services\TwoFactorService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;

/**
 *  GET   /api/platform/2fa/setup     → start (or resume) enrolment, returns secret + otpauth
 *  POST  /api/platform/2fa/setup     → confirm with first TOTP code, returns recovery codes once
 *  POST  /api/platform/2fa/regenerate-recovery → fresh batch of recovery codes
 *  POST  /api/platform/2fa/disable   → tear down 2FA and end every session, this one included
 *
 * Sessions are already authenticated; setup is allowed even when the
 * session is in `2fa_pending` state because the very first enrolment is
 * how a user gets out of that state.
 */
class TwoFactorSetupController extends Controller
{
    private const VERIFY_ATTEMPTS  = 5;
    private const VERIFY_DECAY_SEC = 60 * 5;

    public function __construct(
        private readonly TwoFactorService $twoFactor,
        private readonly AuditLogger $audit,
        private readonly SessionEvictor $sessions,
    ) {}

    public function start(Request $request): JsonResponse
    {
        $user = $request->user();

        if ($this->twoFactor->isEnrolled($user)) {
            // Don't re-emit the secret of an already-confirmed enrolment.
            return response()->json([
                'message' => __('auth.2fa.already_enrolled'),
                'code'    => 'already_enrolled',
            ], 409);
        }

        $payload = $this->twoFactor->beginSetup($user);

        $this->audit->success('platform', '2fa.setup.start', $user);

        return response()->json([
            'secret'  => $payload['secret'],
            'otpauth' => $payload['otpauth'],
        ]);
    }

    public function confirm(Request $request): JsonResponse
    {
        $user = $request->user();

        $key = '2fa-setup|' . $user->id . '|' . $request->ip();
        if (RateLimiter::tooManyAttempts($key, self::VERIFY_ATTEMPTS)) {
            return response()->json([
                'message' => __('auth.2fa.throttled', ['seconds' => RateLimiter::availableIn($key)]),
                'code'    => 'throttled',
            ], 429);
        }

        $data = $request->validate([
            'code' => ['required', 'string', 'max:10'],
        ]);

        $codes = $this->twoFactor->confirmSetup($user, $data['code']);

        if ($codes === null) {
            RateLimiter::hit($key, self::VERIFY_DECAY_SEC);
            $this->audit->denied('platform', '2fa.setup.confirm.fail', $user);
            return response()->json([
                'message' => __('auth.2fa.invalid_code'),
                'code'    => 'invalid_code',
            ], 422);
        }

        RateLimiter::clear($key);

        // Setup confirmed → session is fully verified.
        $request->session()->put('2fa_verified_at', now()->timestamp);
        $request->session()->forget('2fa_pending');

        $this->audit->success('platform', '2fa.setup.confirmed', $user);

        return response()->json(['recovery_codes' => $codes]);
    }

    public function regenerateRecoveryCodes(Request $request): JsonResponse
    {
        $user = $request->user();

        if (!$this->twoFactor->isEnrolled($user)) {
            return response()->json([
                'message' => __('auth.2fa.not_enrolled'),
                'code'    => 'not_enrolled',
            ], 409);
        }

        $codes = $this->twoFactor->regenerateRecoveryCodes($user);

        $this->audit->success('platform', '2fa.recovery.regenerated', $user);

        return response()->json(['recovery_codes' => $codes]);
    }

    public function disable(Request $request): JsonResponse
    {
        $user = $request->user();
        $this->twoFactor->disable($user);

        // Every session ends, this one included, and the next is a password
        // login. Dropping only the verified marker left this session signed in
        // and sent to setup, so whoever held it — a stolen session with a fresh
        // challenge is enough to reach this route — enrolled an authenticator of
        // their own without ever knowing the password.
        $sessionsEnded = $this->sessions->evict($user);
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        $this->audit->success('platform', '2fa.disabled', $user, ['sessions_ended' => $sessionsEnded]);

        return response()->json(['ok' => true]);
    }
}
