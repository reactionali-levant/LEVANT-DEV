<?php

declare(strict_types=1);

namespace App\Platform\Auth\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Auth\Services\SessionEvictor;
use App\Platform\Auth\Services\TwoFactorService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

/**
 *  GET   /api/platform/profile/security    profile + 2fa snapshot
 *  POST  /api/platform/profile/password    change my own password (auth + fresh-2FA)
 *
 * 2FA regenerate-recovery and disable already exist under
 * /api/platform/2fa/* — the React profile page reuses them.
 */
class ProfileSecurityController extends Controller
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly TwoFactorService $twoFactor,
        private readonly SessionEvictor $sessions,
    ) {}

    public function show(Request $request): JsonResponse
    {
        $user = $request->user();

        return response()->json([
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'is_admin' => $user->isAdmin(),
                'role' => $user->role,
                'last_login_at' => $user->last_login_at?->toIso8601String(),
                'password_set_at' => $user->password_set_at?->toIso8601String(),
            ],
            'two_factor' => [
                'enrolled' => $user->hasTwoFactorEnrolled(),
                'recovery_codes_remaining' => $this->twoFactor->unusedRecoveryCodeCount($user),
            ],
        ]);
    }

    /**
     * Self-serve profile edit. The only safe field a user can change
     * here is their own display name — email/role/permissions are
     * admin-managed. Doesn't require fresh 2FA (the route already
     * mounts under 2fa.verified).
     */
    public function updateProfile(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'min:1', 'max:120'],
        ]);

        $user = $request->user();
        if (trim($data['name']) === $user->name) {
            return response()->json(['ok' => true, 'user' => $this->shapeSelf($user)]);
        }

        $user->forceFill(['name' => $data['name']])->save();

        $this->audit->success('platform', 'user.profile.updated', $user, [
            'fields' => ['name'],
        ]);

        return response()->json(['ok' => true, 'user' => $this->shapeSelf($user->refresh())]);
    }

    public function changePassword(Request $request): JsonResponse
    {
        $data = $request->validate([
            'current_password' => ['required', 'string', 'max:255'],
            'new_password' => ['required', 'confirmed', Password::min(10)->mixedCase()->numbers()],
        ]);

        $user = $request->user();

        if (! Hash::check($data['current_password'], $user->password)) {
            $this->audit->denied('platform', 'profile.password.change.fail', $user, [
                'reason' => 'wrong_current_password',
            ]);
            throw ValidationException::withMessages([
                'current_password' => __('auth.failed'),
            ]);
        }

        $user->forceFill([
            'password' => $data['new_password'],
            'password_set_at' => now(),
        ])->save();

        // Kill all existing extension tokens — the user knows the new
        // password and will re-pair if needed — and every OTHER browser
        // session: changing a password is how a person locks out a session
        // they did not start, so this one is kept and the rest end.
        $user->tokens()->delete();
        $sessionsEnded = $this->sessions->evict($user, $request->session()->getId());

        $this->audit->success('platform', 'user.password.changed', $user, [
            'other_sessions_ended' => $sessionsEnded,
        ]);

        return response()->json(['ok' => true]);
    }

    /** Public-safe shape for the authenticated user. */
    private function shapeSelf(User $u): array
    {
        return [
            'id' => $u->id,
            'name' => $u->name,
            'email' => $u->email,
            'is_admin' => $u->isAdmin(),
            'role' => $u->role,
        ];
    }
}
