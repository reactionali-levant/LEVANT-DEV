<?php

declare(strict_types=1);

namespace App\Platform\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Services\Claim\RequestOwnershipReleaseService;
use App\Platform\Audit\AuditLogger;
use App\Platform\Auth\Models\UserInvite;
use App\Platform\Auth\Services\IntakeIdentityLinkGuard;
use App\Platform\Auth\Services\InviteCollisionGuard;
use App\Platform\Auth\Services\PermissionManagerGuard;
use App\Platform\Auth\Services\SessionEvictor;
use App\Platform\Auth\Services\TelegramLinkService;
use App\Platform\Auth\Services\TwoFactorService;
use App\Platform\Auth\Services\UserRoleService;
use App\Platform\Auth\Support\AccessChangeRefused;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

/**
 * Admin user management.
 *
 *  GET    /admin/users                  list (paginated, ?q=)
 *  GET    /admin/users/{id}             detail (single user)
 *  POST   /admin/users/{id}/disable     (fresh-2FA)
 *  POST   /admin/users/{id}/enable      (fresh-2FA)
 *  POST   /admin/users/{id}/reset-password  (fresh-2FA) → returns one-time pwd
 *  POST   /admin/users/{id}/reset-2fa       (fresh-2FA)
 *
 * The SPA receives the normalized role for explicit Billing administration; authorization remains server-side.
 * Self-disable / self-2fa-reset are refused as a foot-gun guard.
 */
class UsersController extends Controller
{
    private const PAGE_SIZE = 50;

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly TwoFactorService $twoFactor,
        private readonly TelegramLinkService $telegramLinks,
        private readonly UserRoleService $roles,
        private readonly InviteCollisionGuard $collisions,
        private readonly UserDeletionService $deletions,
        private readonly PermissionManagerGuard $managers,
        private readonly SessionEvictor $sessions,
        private readonly RequestOwnershipReleaseService $requestReleases,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q', ''));

        // A deleted user is a tombstone kept for history, not a person to
        // manage: never listed, and every per-person action below answers
        // `user_not_found` for one.
        $query = User::query()->notDeleted()->orderByDesc('id');
        if ($q !== '') {
            $query->where(function ($w) use ($q): void {
                $w->where('email', 'like', "%{$q}%")
                    ->orWhere('name', 'like', "%{$q}%");
            });
        }

        $page = $query->paginate(self::PAGE_SIZE);

        return response()->json([
            'users' => collect($page->items())->map(fn (User $u) => $this->shape($u))->values(),
            'meta' => [
                'page' => $page->currentPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
                'last_page' => $page->lastPage(),
            ],
        ]);
    }

    public function show(int $id): JsonResponse
    {
        $u = User::query()->notDeleted()->find($id);
        if (! $u) {
            return $this->json('user_not_found', 404, __('platform.admin.user_not_found'));
        }

        return response()->json(['user' => $this->shape($u)]);
    }

    /**
     * Create a single-use invite. Plain-text token is shown ONCE in the
     * response; only the SHA-256 hash hits the DB.
     */
    public function invite(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'name' => ['nullable', 'string', 'max:120'],
            // An existing, ACTIVE role from `platform_roles` — the shipped six
            // or one an administrator created. A deactivated role keeps its
            // members but is never handed to somebody new.
            'role' => ['required', 'string', Rule::exists('platform_roles', 'key')->where('is_active', true)],
            'ttl_hours' => ['nullable', 'integer', 'between:1,720'],
            // Optional Telegram chat ID — pre-validated here so the
            // admin gets the duplicate/format error inline. The link is
            // only realised after invite acceptance creates the user.
            'telegram_chat_id' => ['nullable', 'string', 'max:32'],
            // Explicit, because replacing a pending invitation discards whoever
            // it was originally for.
            'replace_pending' => ['sometimes', 'boolean'],
        ]);

        // Trim as well as lower. The intake services always did both; this
        // endpoint did not, so two spellings of one address could reach the
        // uniqueness check as different strings.
        $email = InviteCollisionGuard::normalizeEmail($data['email']);

        // One address is one person. Refused here rather than discovered at
        // acceptance, where it used to take over the existing account.
        try {
            $this->collisions->assertInvitable($email, $data['role']);
            $this->collisions->assertPendingInviteReplaceable(
                $email,
                ['role' => $data['role']],
                (bool) ($data['replace_pending'] ?? false),
            );
        } catch (InvalidArgumentException $e) {
            return $this->json($e->getMessage(), 409, __('platform.admin.'.$e->getMessage()));
        }
        $name = (string) ($data['name'] ?? explode('@', $email)[0]);
        $ttl = (int) ($data['ttl_hours'] ?? 168);
        $token = bin2hex(random_bytes(24));

        // Validate the Telegram chat ID up front if provided. We don't
        // store it here — the link happens once the invite is accepted
        // (the invite controller is where the user row gets created).
        $tgChatId = null;
        if (! empty($data['telegram_chat_id'])) {
            try {
                $tgChatId = $this->telegramLinks->normalize($data['telegram_chat_id']);
            } catch (InvalidArgumentException) {
                return $this->json(TelegramLinkService::ERR_INVALID, 422, __('platform.admin.telegram_invalid'));
            }
            if (User::where('telegram_chat_id', $tgChatId)->exists()) {
                return $this->json(TelegramLinkService::ERR_DUPLICATE, 422, __('platform.admin.telegram_taken'));
            }
        }

        $invite = UserInvite::updateOrCreate(
            ['email' => $email],
            [
                'name' => $name,
                'role' => $data['role'],
                'telegram_chat_id' => $tgChatId,
                'token_hash' => UserInvite::hashToken($token),
                'invited_by_user_id' => $request->user()->id,
                'expires_at' => now()->addHours($ttl),
                'accepted_at' => null,
                'accepted_user_id' => null,
            ],
        );

        $this->audit->success('platform', 'user.invited', $request->user(), [
            'invitee_email' => $email,
            'invite_id' => $invite->id,
            'role' => $data['role'],
            'telegram_chat_id' => $tgChatId,
        ]);

        return response()->json([
            'invite' => [
                'email' => $email,
                'name' => $name,
                'role' => $data['role'],
                'expires_at' => $invite->expires_at->toIso8601String(),
                'url' => url('/invite?t='.$token),
            ],
            'note' => __('platform.admin.password_reset_note'),
        ], 201);
    }

    public function disable(Request $request, int $id): JsonResponse
    {
        $actor = $request->user();
        $user = User::query()->notDeleted()->find($id);

        if (! $user) {
            return $this->json('user_not_found', 404, __('platform.admin.user_not_found'));
        }
        if ($user->id === $actor->id) {
            return $this->json('cannot_self', 422, __('platform.admin.cannot_self'));
        }

        if ($user->disabled_at === null) {
            // Disabling is the one ordinary way to lose the last person who
            // can manage roles and permissions (deletion requires disabling
            // first, and nobody can revoke that key from themselves).
            try {
                DB::transaction(function () use ($user): void {
                    $this->managers->assertNotLastManager($user);
                    $user->forceFill(['disabled_at' => now()])->save();
                    $user->tokens()->delete();
                }, 3);
            } catch (AccessChangeRefused $refused) {
                $this->audit->denied('platform', 'user.disable_denied', $actor, [
                    'target_user_id' => $user->id,
                    'reason' => $refused->errorCode,
                ]);

                return $this->json($refused->errorCode, $refused->status, __('platform.admin.'.$refused->errorCode));
            }
        }

        // A disabled person works nothing: the requests their Operator row owns
        // go back to being claimable by the Classification's other Operators
        // (2026-10-22), rather than waiting on somebody who cannot act.
        foreach (IntakeOperator::query()->where('user_id', $user->id)->get() as $operator) {
            $this->requestReleases->release($operator, null, RequestOwnershipReleaseService::REASON_USER_DISABLED, $actor);
        }

        $this->audit->success('platform', 'user.disabled', $actor, [
            'target_user_id' => $user->id,
            'target_email' => $user->email,
        ]);

        return response()->json(['user' => $this->shape($user->refresh())]);
    }

    public function enable(Request $request, int $id): JsonResponse
    {
        $actor = $request->user();
        $user = User::query()->notDeleted()->find($id);

        if (! $user) {
            return $this->json('user_not_found', 404, __('platform.admin.user_not_found'));
        }

        if ($user->disabled_at !== null) {
            $user->forceFill(['disabled_at' => null])->save();
        }

        $this->audit->success('platform', 'user.enabled', $actor, [
            'target_user_id' => $user->id,
            'target_email' => $user->email,
        ]);

        return response()->json(['user' => $this->shape($user->refresh())]);
    }

    /**
     * Mints a one-time temporary password and returns it once. The user
     * MUST log in with it and change it via /profile/security. The plain
     * text never reaches audit metadata (only the audit row's existence
     * is recorded).
     */
    public function resetPassword(Request $request, int $id): JsonResponse
    {
        $actor = $request->user();
        $user = User::query()->notDeleted()->find($id);
        if (! $user) {
            return $this->json('user_not_found', 404, __('platform.admin.user_not_found'));
        }

        $temp = $this->generateTempPassword();
        $user->forceFill([
            'password' => $temp,        // hashed cast
            'password_set_at' => null,         // forces a change-password prompt later
        ])->save();

        // Force re-login on every device: the extension's tokens AND every
        // browser session. Tokens alone left a stolen session signed in through
        // the reset meant to recover the account. An administrator resetting
        // their own password keeps the session they are using.
        $user->tokens()->delete();
        $sessionsEnded = $this->sessions->evict(
            $user,
            $user->id === $actor->id ? $request->session()->getId() : null,
        );

        $this->audit->success('platform', 'user.password.reset_by_admin', $actor, [
            'target_user_id' => $user->id,
            'target_email' => $user->email,
            'sessions_ended' => $sessionsEnded,
        ]);

        return response()->json([
            'temporary_password' => $temp,
            'note' => __('platform.admin.password_reset_note'),
        ]);
    }

    /**
     * Wipe a user's 2FA enrolment + recovery codes. Their next login
     * lands them on /setup-2fa.
     */
    public function reset2FA(Request $request, int $id): JsonResponse
    {
        $actor = $request->user();
        $user = User::query()->notDeleted()->find($id);
        if (! $user) {
            return $this->json('user_not_found', 404, __('platform.admin.user_not_found'));
        }
        if ($user->id === $actor->id) {
            return $this->json('cannot_self', 422, __('platform.admin.cannot_self'));
        }

        $this->twoFactor->disable($user);
        $user->tokens()->delete();   // tokens live alongside an authenticated session — invalidate.
        // And the sessions themselves: a surviving session was sent to 2FA
        // setup and could enrol an authenticator of its own choosing.
        $sessionsEnded = $this->sessions->evict($user);

        $this->audit->success('platform', 'user.2fa.reset_by_admin', $actor, [
            'target_user_id' => $user->id,
            'target_email' => $user->email,
            'sessions_ended' => $sessionsEnded,
        ]);

        return response()->json(['user' => $this->shape($user->refresh())]);
    }

    /**
     * Edit basic info: name, email, role. Each field is independently
     * optional; only the supplied keys are mutated. Role and email
     * changes get their own audit row in addition to `user.updated`.
     *
     * Foot-gun guards:
     *   - Admins cannot change their own role (locking themselves out
     *     of admin would brick the platform).
     *   - Admins cannot change their own email here — they'd be
     *     editing the credential they're authenticated with. They can
     *     still do it via /profile (future work) but not via the admin
     *     surface to keep this endpoint about managing OTHER users.
     */
    public function update(Request $request, int $id): JsonResponse
    {
        $actor = $request->user();
        $user = User::query()->notDeleted()->find($id);
        if (! $user) {
            return $this->json('user_not_found', 404, __('platform.admin.user_not_found'));
        }

        $data = $request->validate([
            'name' => ['nullable', 'string', 'min:1', 'max:120'],
            'email' => ['nullable', 'email', 'max:255',
                Rule::unique('users', 'email')->ignore($user->id),
            ],
            // Active, unless it is the role the user already holds: re-sending
            // an unchanged, since-deactivated role is not an assignment, and
            // refusing it would block an unrelated name edit. Checked here,
            // before anything is saved, so a refused role never leaves a
            // half-applied edit behind.
            'role' => ['nullable', 'string', function (string $attribute, mixed $value, \Closure $fail) use ($user): void {
                $query = DB::table('platform_roles')->where('key', $value);
                if ($value !== $user->role) {
                    $query->where('is_active', true);
                }
                if (! $query->exists()) {
                    $fail(__('validation.exists', ['attribute' => $attribute]));
                }
            }],
        ]);

        $changes = [];
        $oldEmail = $user->email;
        $oldRole = $user->role ?: ($user->is_admin ? User::ROLE_ADMIN : User::ROLE_EMPLOYEE);
        $newRole = null;

        if (array_key_exists('name', $data) && $data['name'] !== null && $data['name'] !== $user->name) {
            $user->name = $data['name'];
            $changes[] = 'name';
        }

        if (array_key_exists('email', $data) && $data['email'] !== null) {
            $newEmail = mb_strtolower($data['email']);
            if ($newEmail !== mb_strtolower($oldEmail)) {
                if ($user->id === $actor->id) {
                    return $this->json('cannot_self', 422, __('platform.admin.cannot_self'));
                }
                $user->email = $newEmail;
                $changes[] = 'email';
            }
        }

        if (array_key_exists('role', $data) && $data['role'] !== null && $data['role'] !== $oldRole) {
            if ($user->id === $actor->id) {
                return $this->json('cannot_self', 422, __('platform.admin.cannot_self'));
            }
            $newRole = $data['role'];
            $changes[] = 'role';
        }

        if (empty($changes)) {
            return response()->json(['user' => $this->shape($user)]);
        }

        // The role first: it is the part that can be refused, and a refused
        // edit must not leave the name or email half-applied behind it.
        if ($newRole !== null) {
            try {
                $this->roles->changeByAdmin($actor, $user, $newRole);
            } catch (InvalidArgumentException $e) {
                if ($e->getMessage() !== IntakeIdentityLinkGuard::ERR_LINKED) {
                    throw $e;
                }

                return $this->intakeIdentityLinked();
            }
        }
        $user->save();

        // Per-field audit for the high-signal changes; one umbrella row
        // for the rest. Audit metadata never carries the password / 2fa
        // secret / token — none of which this endpoint touches anyway.
        if (in_array('email', $changes, true)) {
            $this->audit->success('platform', 'user.email.changed', $actor, [
                'target_user_id' => $user->id,
                'old_email' => $oldEmail,
                'new_email' => $user->email,
            ]);
        }
        $this->audit->success('platform', 'user.updated', $actor, [
            'target_user_id' => $user->id,
            'target_email' => $user->email,
            'fields' => $changes,
        ]);

        return response()->json(['user' => $this->shape($user->refresh())]);
    }

    /**
     * Revoke every Sanctum token belonging to the target user. Used
     * to nuke compromised devices wholesale.
     */
    public function revokeAllTokens(Request $request, int $id): JsonResponse
    {
        $actor = $request->user();
        $user = User::query()->notDeleted()->find($id);
        if (! $user) {
            return $this->json('user_not_found', 404, __('platform.admin.user_not_found'));
        }

        $count = $user->tokens()->count();
        $user->tokens()->delete();

        $this->audit->success('platform', 'user.tokens.revoked_by_admin', $actor, [
            'target_user_id' => $user->id,
            'target_email' => $user->email,
            'count' => $count,
        ]);

        return response()->json(['ok' => true, 'revoked' => $count]);
    }

    /**
     * Link (or change) the user's Telegram chat ID. Fresh-2FA gated.
     */
    public function linkTelegram(Request $request, int $id): JsonResponse
    {
        $actor = $request->user();
        $user = User::query()->notDeleted()->find($id);
        if (! $user) {
            return $this->json('user_not_found', 404, __('platform.admin.user_not_found'));
        }

        $data = $request->validate([
            'telegram_chat_id' => ['required', 'string', 'max:32'],
        ]);

        try {
            $user = $this->telegramLinks->link($actor, $user, $data['telegram_chat_id']);
        } catch (InvalidArgumentException $e) {
            $code = $e->getMessage();
            if ($code === TelegramLinkService::ERR_CHAT_HELD) {
                // The request is fine; another person's Intake identity holds
                // the chat. The person's own rows move with it, so that is the
                // only refusal left here.
                return $this->json($code, 409, __('platform.admin.intake_chat_in_use'));
            }
            $msg = match ($code) {
                TelegramLinkService::ERR_DUPLICATE => __('platform.admin.telegram_taken'),
                TelegramLinkService::ERR_INVALID => __('platform.admin.telegram_invalid'),
                default => __('platform.admin.telegram_invalid'),
            };

            return $this->json($code, 422, $msg);
        }

        return response()->json(['user' => $this->shape($user)]);
    }

    /**
     * Clear the user's Telegram chat ID. Idempotent. Fresh-2FA gated.
     */
    public function unlinkTelegram(Request $request, int $id): JsonResponse
    {
        $actor = $request->user();
        $user = User::query()->notDeleted()->find($id);
        if (! $user) {
            return $this->json('user_not_found', 404, __('platform.admin.user_not_found'));
        }

        // Never refused: the person's Intake rows move to the `pending:`
        // placeholder with it (`TelegramLinkService::unlink()`).
        $user = $this->telegramLinks->unlink($actor, $user);

        return response()->json(['user' => $this->shape($user)]);
    }

    /**
     * The user is an active Intake Sender or Supervisor, and this role change
     * would leave that identity describing somebody without the role it needs.
     * 409, because the request is fine and the state is what refuses it; the
     * fix is to retire the identity on its own page first.
     */
    private function intakeIdentityLinked(): JsonResponse
    {
        return $this->json(IntakeIdentityLinkGuard::ERR_LINKED, 409, __('platform.admin.intake_identity_linked'));
    }

    /**
     * What deleting this user would do — the same answer the delete itself
     * acts on, counted and never named: the live work that refuses it, what
     * goes with the account, and which Intake identities are retired.
     */
    public function deletionImpact(Request $request, int $id): JsonResponse
    {
        $user = User::query()->notDeleted()->find($id);
        if (! $user) {
            return $this->json('user_not_found', 404, __('platform.admin.user_not_found'));
        }

        return response()->json(['impact' => $this->deletions->impact($request->user(), $user)]);
    }

    /**
     * Delete a user: the account becomes a tombstone (`UserDeletionService`).
     *
     * Refused if:
     *   - the target is the actor (cannot delete self)
     *   - the user is still active (must be disabled first — which is also
     *     where the last permission manager is protected)
     *   - work is still waiting on them (`user_delete_blocked`, 409, with the
     *     counted reasons)
     *
     * Their history stays attributed to them; their sign-in, tokens, sessions,
     * 2FA, Telegram link, permissions, grants and mailbox access do not, and
     * their Intake identities are retired. The address and chat are free for
     * somebody else.
     */
    public function destroy(Request $request, int $id): JsonResponse
    {
        $actor = $request->user();
        $user = User::query()->notDeleted()->find($id);
        if (! $user) {
            return $this->json('user_not_found', 404, __('platform.admin.user_not_found'));
        }
        if ($user->id === $actor->id) {
            return $this->json('cannot_self', 422, __('platform.admin.cannot_self'));
        }
        if ($user->disabled_at === null) {
            return $this->json('must_disable_first', 422, __('platform.admin.delete_must_disable'));
        }

        $email = $user->email;
        $hadTgChat = $user->telegram_chat_id;

        try {
            $summary = $this->deletions->delete($actor, $user);
        } catch (UserDeletionBlocked $blocked) {
            return response()->json([
                'code' => 'user_delete_blocked',
                'message' => __('platform.admin.user_delete_blocked'),
                'blockers' => $blocked->blockers,
            ], 409);
        }

        $this->audit->success('platform', 'user.deleted', $actor, [
            'target_user_id' => $id,
            'target_email' => $email,
            'telegram_chat_id' => $hadTgChat,
            'removed' => $summary['removed'],
            'retired' => $summary['retired'],
        ]);

        return response()->json(['ok' => true, 'removed' => $summary['removed'], 'retired' => $summary['retired']]);
    }

    /**
     * @return array<string, mixed>
     */
    private function shape(User $u): array
    {
        return [
            'id' => $u->id,
            'name' => $u->name,
            'email' => $u->email,
            'is_admin' => $u->isAdmin(),
            'role' => $u->role,
            'is_disabled' => $u->disabled_at !== null,
            'last_login_at' => $u->last_login_at?->toIso8601String(),
            'created_at' => $u->created_at?->toIso8601String(),
            'has_two_factor' => $u->hasTwoFactorEnrolled(),
            'telegram_chat_id' => $u->telegram_chat_id,
            'telegram_linked_at' => $u->telegram_linked_at?->toIso8601String(),
        ];
    }

    private function json(string $code, int $status, string $message): JsonResponse
    {
        return response()->json(['code' => $code, 'message' => $message], $status);
    }

    private function generateTempPassword(): string
    {
        // 16 bytes → 22 base64 chars + 2 digits → satisfies Laravel's
        // Password::min(10)->mixedCase()->numbers() rule used elsewhere.
        $raw = random_bytes(16);

        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=').random_int(10, 99);
    }
}
