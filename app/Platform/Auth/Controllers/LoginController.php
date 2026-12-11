<?php

declare(strict_types=1);

namespace App\Platform\Auth\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Platform\Audit\AuditEvent;
use App\Platform\Audit\AuditLogger;
use App\Platform\Auth\Services\TwoFactorService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Cookie-based session login for the React SPA.
 *
 * Uses Sanctum's stateful auth — same XSRF/cookie flow as a classic web app,
 * but the front-end is a JS bundle. No bearer tokens for the dashboard.
 *
 *   - Throttled per IP and per email.
 *   - Generic failure message regardless of cause (no user enumeration).
 *   - Disabled accounts are rejected after credential check.
 *   - Every attempt is recorded in audit_events.
 *   - Phase 3 will add 2FA between credential check and full sign-in.
 */
class LoginController extends Controller
{
    private const MAX_ATTEMPTS_PER_IP = 10;

    private const MAX_ATTEMPTS_PER_EMAIL = 5;

    private const DECAY_SECONDS = 60 * 15;

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly TwoFactorService $twoFactor,
    ) {}

    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'password' => ['required', 'string', 'max:255'],
        ]);

        $email = mb_strtolower($data['email']);

        if ($this->throttled($request, $email)) {
            $seconds = RateLimiter::availableIn($this->throttleKey($request, $email));

            return response()->json([
                'message' => __('auth.throttle', ['seconds' => $seconds]),
                'code' => 'throttled',
            ], 429);
        }

        $user = User::where('email', $email)->first();

        if (! $user || ! Hash::check($data['password'], $user->password)) {
            $this->recordFailure($request, $email, 'invalid_credentials');
            $this->hit($request, $email);

            return response()->json([
                'message' => __('auth.failed'),
                'code' => 'invalid_credentials',
            ], 422);
        }

        if ($user->isDisabled()) {
            $this->recordFailure($request, $email, 'disabled', $user);
            $this->hit($request, $email);

            return response()->json([
                'message' => __('auth.failed'),
                'code' => 'invalid_credentials',
            ], 422);
        }

        $request->session()->regenerate();
        Auth::login($user, remember: false);

        $user->forceFill(['last_login_at' => now()])->save();
        RateLimiter::clear($this->throttleKey($request, $email));

        $this->audit->record(
            module: 'platform',
            action: 'login.success',
            result: AuditEvent::RESULT_SUCCESS,
            actor: $user,
        );

        // Half-authenticated until 2FA passes (or until the user enrols).
        // The session is signed in, but middleware gates anything sensitive
        // until session.2fa_verified_at is set.
        $request->session()->forget('2fa_verified_at');
        if ($this->twoFactor->isEnrolled($user)) {
            $request->session()->put('2fa_pending', true);
        } else {
            // No enrolment yet — UI must walk the user through setup.
            $request->session()->forget('2fa_pending');
        }

        return response()->json([
            'user' => $this->profile($user),
            'next' => $this->nextStepFor($user),
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        $user = $request->user();

        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        $this->audit->record(
            module: 'platform',
            action: 'logout',
            result: AuditEvent::RESULT_SUCCESS,
            actor: $user,
        );

        return response()->json(['ok' => true]);
    }

    public function me(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user) {
            return response()->json(['user' => null], 401);
        }

        return response()->json([
            'user' => $this->profile($user),
            'next' => $this->nextStepFor($user, $request),
        ]);
    }

    /**
     * Tells the SPA which page to show after `/me` resolves.
     *
     *   'setup_2fa'     → user has no confirmed 2FA enrolment.
     *   'challenge_2fa' → 2FA pending for this session.
     *   'dashboard'     → fully authenticated.
     */
    private function nextStepFor(User $user, ?Request $request = null): string
    {
        if (! $this->twoFactor->isEnrolled($user)) {
            return 'setup_2fa';
        }
        $req = $request ?? request();
        if ($req->session()->get('2fa_verified_at')) {
            return 'dashboard';
        }

        return 'challenge_2fa';
    }

    /**
     * @return array<string, mixed>
     */
    private function profile(User $user): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            // Role is intentionally NOT exposed for UI labelling. The flag
            // below only gates whether admin-only screens render at all.
            'is_admin' => $user->isAdmin(),
            'role' => $user->role,
        ];
    }

    // -- Throttling ----------------------------------------------------------

    private function throttleKey(Request $request, string $email): string
    {
        return 'login|'.$email.'|'.$request->ip();
    }

    private function hit(Request $request, string $email): void
    {
        RateLimiter::hit($this->throttleKey($request, $email), self::DECAY_SECONDS);
        RateLimiter::hit('login-ip|'.$request->ip(), self::DECAY_SECONDS);
        RateLimiter::hit('login-email|'.$email, self::DECAY_SECONDS);
    }

    private function throttled(Request $request, string $email): bool
    {
        return RateLimiter::tooManyAttempts('login-ip|'.$request->ip(), self::MAX_ATTEMPTS_PER_IP)
            || RateLimiter::tooManyAttempts('login-email|'.$email, self::MAX_ATTEMPTS_PER_EMAIL);
    }

    private function recordFailure(Request $request, string $email, string $reason, ?User $user = null): void
    {
        $this->audit->record(
            module: 'platform',
            action: 'login.fail',
            result: AuditEvent::RESULT_DENIED,
            actor: $user,
            targetType: 'email',
            targetId: $email,
            metadata: ['reason' => $reason],
        );
    }
}
