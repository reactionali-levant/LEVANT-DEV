<?php

declare(strict_types=1);

namespace App\Platform\Auth\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\StarlinkIntake\Services\Identity\IdentityProvisioningFinalizer;
use App\Platform\Audit\AuditLogger;
use App\Platform\Auth\Models\UserInvite;
use App\Platform\Auth\Services\InviteCollisionGuard;
use App\Platform\Auth\Services\TelegramLinkService;
use App\Platform\Auth\Services\UserRoleService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rules\Password;
use InvalidArgumentException;
use Throwable;

/**
 * JSON API for invite acceptance — consumed by the React SPA.
 *
 *  GET  /api/platform/invite?t=<token>   → returns invite preview
 *  POST /api/platform/invite/accept      → consumes invite, sets password, logs in
 */
class InviteController extends Controller
{
    /** Distinguishes "this link is spent" from "provisioning refused". */
    private const ERR_INVITE_INVALID = 'invite_invalid';

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly TelegramLinkService $telegramLinks,
        private readonly UserRoleService $roles,
        private readonly IdentityProvisioningFinalizer $identities,
    ) {}

    public function show(Request $request): JsonResponse
    {
        $token = (string) $request->query('t', '');
        $invite = $this->findValidInvite($token);
        if (! $invite) {
            return response()->json([
                'message' => __('auth.invite_invalid'),
                'code' => 'invite_invalid',
            ], 410);
        }

        // Reveal only what the acceptance form needs.
        return response()->json([
            'invite' => [
                'name' => $invite->name,
                'email' => $invite->email,
            ],
        ]);
    }

    /**
     * Accept an invitation. All of it, or none of it.
     *
     * The account, its password, its role and — for a sender or supervisor —
     * its scope assignment and compatibility record are one transaction. That
     * matters because these are not independent facts: a `sender` with no
     * entity assignment is an account that can sign in and see nothing, with no
     * invitation left to retry and nothing but a database edit to repair it.
     *
     * So if any step fails, nothing is written. The invitation is not consumed,
     * no user is created, no password is set, and the same link works again
     * once whatever broke is fixed — a deactivated entity, usually. Retry is
     * the invitee opening their link a second time; there is no separate
     * recovery mechanism to remember, because there is no partial state to
     * recover from.
     *
     * The invitation row is locked and re-checked inside the transaction, so
     * two simultaneous submissions of the same link cannot both proceed. That
     * is stronger than the previous read-then-write, not weaker.
     *
     * Everything with a side effect outside the database — logging in,
     * regenerating the session — happens after the commit.
     */
    public function accept(Request $request): JsonResponse
    {
        $data = $request->validate([
            'token' => ['required', 'string', 'max:200'],
            'password' => ['required', 'confirmed', Password::min(10)->mixedCase()->numbers()],
        ]);

        // Cheap pre-check so an expired or spent link never takes a row lock.
        // The authoritative check is inside the transaction.
        if ($this->findValidInvite($data['token']) === null) {
            return $this->inviteInvalid();
        }

        try {
            [$user, $inviteId] = DB::transaction(function () use ($data): array {
                $invite = UserInvite::query()
                    ->where('token_hash', UserInvite::hashToken($data['token']))
                    ->lockForUpdate()
                    ->first();

                if ($invite === null || ! $invite->isUsable()) {
                    throw new InvalidArgumentException(self::ERR_INVITE_INVALID);
                }

                $user = $this->establishUser($invite, $data['password']);
                $this->linkPreBoundTelegram($invite, $user);

                $invite->forceFill([
                    'accepted_at' => now(),
                    'accepted_user_id' => $user->id,
                ])->save();

                // A sender or supervisor invitation carries a hierarchy the
                // platform invite knows nothing about. It is settled here, in
                // the same transaction, so the identity is complete before the
                // account exists at all rather than shortly afterwards.
                $this->identities->finalize($invite, $user);

                return [$user, $invite->id];
            }, 3);
        } catch (Throwable $e) {
            return $this->rejectAcceptance($e);
        }

        Auth::login($user);
        $request->session()->regenerate();
        // New user has no 2FA yet — SPA will route them to /setup-2fa.
        $request->session()->forget('2fa_verified_at');
        $request->session()->forget('2fa_pending');

        $this->audit->success('platform', 'user.invite.accepted', $user, [
            'invite_id' => $inviteId,
        ]);

        return response()->json([
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'is_admin' => $user->isAdmin(),
                'role' => $user->role,
            ],
            'next' => 'setup_2fa',
        ]);
    }

    /** Creates the account, or takes over the one this address already has. */
    /**
     * Creates the account, or finishes onboarding the one this address has.
     *
     * ## The boundary
     *
     * It never takes over an ESTABLISHED account. Whoever holds an invitation
     * link for an address could otherwise set that account s password, replace
     * its name, and clear its `disabled_at` — so a link issued for one person
     * was, for any address already in use, a password reset and a reactivation
     * for somebody else s account. That is how one real account ended up
     * holding two people s data.
     *
     * `password_set_at` is the domain s own marker for "has finished
     * onboarding", the same one the sender payload reports as `has_password`;
     * an administrative password reset clears it deliberately so a person can
     * be onboarded again, and that case still works.
     *
     * The invitation guard refuses this at creation time, so reaching here
     * means a link minted before that guard existed. It is refused anyway:
     * a guard that only exists on the way in is a guard somebody eventually
     * walks around.
     */
    private function establishUser(UserInvite $invite, string $password): User
    {
        $user = User::where('email', InviteCollisionGuard::normalizeEmail($invite->email))
            ->lockForUpdate()->first();

        if ($user !== null && $user->password_set_at !== null) {
            throw new InvalidArgumentException(InviteCollisionGuard::ERR_ESTABLISHED);
        }

        if ($user === null) {
            $user = User::create([
                'name' => $invite->name,
                'email' => $invite->email,
                'password' => $password,
                'invited_by_user_id' => $invite->invited_by_user_id,
                'invited_at' => $invite->created_at,
            ]);
            // Trust-bearing columns are never mass-assignable (see User::$fillable).
            $user->forceFill(['password_set_at' => now()])->save();

            return $this->roles->applyInvitedRole($user, $invite->role);
        }

        $user->forceFill([
            'name' => $invite->name ?: $user->name,
            'password' => $password,
            'password_set_at' => now(),
            'disabled_at' => null,
        ])->save();

        return $this->roles->applyInvitedRole($user, $invite->role);
    }

    /**
     * Wire up a chat id the inviter pre-bound, if it is still free.
     *
     * A duplicate or malformed id is swallowed: onboarding does not depend on
     * Telegram, and an admin can link it afterwards from the user-detail page.
     * Failing the whole acceptance over it would be a worse trade.
     */
    private function linkPreBoundTelegram(UserInvite $invite, User $user): void
    {
        if (empty($invite->telegram_chat_id) || $user->telegram_chat_id !== null) {
            return;
        }

        try {
            $this->telegramLinks->link($invite->inviter ?? $user, $user, (string) $invite->telegram_chat_id);
        } catch (InvalidArgumentException) {
            // duplicate/invalid — leave unlinked.
        }
    }

    /**
     * Nothing was written. Say so, in terms the page can act on.
     *
     * The reason is one of this codebase's own short codes — `entity_inactive`,
     * `role_mismatch` and so on — never an exception message, which could carry
     * anything. No token, password, TOTP secret or chat id appears in the
     * response or in the audit entry.
     */
    private function rejectAcceptance(Throwable $e): JsonResponse
    {
        if ($e instanceof InvalidArgumentException && $e->getMessage() === self::ERR_INVITE_INVALID) {
            return $this->inviteInvalid();
        }

        $reason = $e instanceof InvalidArgumentException ? $e->getMessage() : 'provisioning_failed';

        /*
         * The address already belongs to somebody. Answered with its own code
         * and its own sentence rather than the generic one, because the reader
         * is the invitee and the two situations need opposite actions: retrying
         * the link is exactly what will not help here, and "contact the admin"
         * is only useful once they know what to say.
         *
         * Nothing about the existing account is described — not the name on it,
         * not whether it is disabled — because whoever holds this link has not
         * proved they own that address.
         */
        if ($reason === InviteCollisionGuard::ERR_ESTABLISHED) {
            $this->audit->denied('platform', 'user.invite.email_taken', null, [
                'invite_id' => null,
            ]);

            return response()->json([
                'message' => __('auth.invite_email_taken'),
                'code' => InviteCollisionGuard::ERR_ESTABLISHED,
                'reason' => $reason,
                'retryable' => false,
                'next' => 'contact_admin',
            ], 409);
        }

        // Written outside the rolled-back transaction, so the operator can see
        // what happened even though nothing else survived.
        $this->audit->error('platform', 'user.invite.provisioning_failed', null, [
            'reason' => $reason,
        ]);

        /*
         * And the exception itself, to the log, when it is not one of our own
         * named refusals.
         *
         * `provisioning_failed` is what every unexpected Throwable degrades to,
         * and nothing anywhere recorded which one it was: the exception is
         * caught here, so it never reaches the central handler, and the audit
         * row carries only the degraded code. A real acceptance failure was
         * therefore undiagnosable — the operator saw "try the link again", the
         * link failed identically every time, and there was no trace to follow.
         *
         * Class, message and location only, and only to the log channel: this
         * never enters the HTTP response, where it could describe the estate to
         * whoever holds the link, and never the audit metadata, which is
         * deny-listed for good reason.
         */
        if ($reason === 'provisioning_failed') {
            Log::error('platform.invite.provisioning_failed', [
                'exception' => $e::class,
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);
        }

        return response()->json([
            'message' => __('auth.invite_provisioning_failed'),
            'code' => 'provisioning_failed',
            'reason' => $reason,
            // The link still works. That is the recovery path.
            'retryable' => true,
            'next' => 'retry_invitation',
        ], 409);
    }

    private function inviteInvalid(): JsonResponse
    {
        return response()->json([
            'message' => __('auth.invite_invalid'),
            'code' => 'invite_invalid',
        ], 410);
    }

    private function findValidInvite(string $plainToken): ?UserInvite
    {
        if ($plainToken === '') {
            return null;
        }
        $invite = UserInvite::where('token_hash', UserInvite::hashToken($plainToken))->first();

        return $invite && $invite->isUsable() ? $invite : null;
    }
}
