<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\Identity;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\Accounts\Services\AccountScopeResolver;
use App\Modules\StarlinkHelper\Models\CodeRequestLog;
use App\Modules\StarlinkHelper\Models\TelegramUser;
use App\Modules\StarlinkIntake\Models\IntakeIdentityProvisioning;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakePartySupervisor;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Platform\Audit\AuditLogger;
use App\Platform\Auth\Models\PlatformUserPermission;
use App\Platform\Auth\Models\UserInvite;
use App\Platform\Auth\Services\IntakeIdentityLinkGuard;
use App\Platform\Auth\Services\InviteCollisionGuard;
use App\Platform\Auth\Services\TelegramLinkService;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Inviting and linking a Classification Supervisor.
 *
 * Delegable, and only by name: the record is `starlink-intake.supervisors.manage`,
 * the one Classification it approves for is
 * `starlink-intake.supervisor-classifications.manage`, and its Telegram chat is
 * `starlink-intake.supervisors.telegram.manage` — decided by
 * `IntakeIdentityManagementAuthorizer`. `admin` holds all three by role; no
 * other role is seeded any of them, and `senders.manage` — which employees and
 * supervisors hold for the sender workflow — reaches nothing here. A role that
 * decides who may approve activation requests for a whole branch is not
 * something its own holders hand out by default.
 *
 * The single rule that shapes this file: **the supervisor row is never
 * replaced.** `intake_submissions.approved_by_supervisor_id` and
 * `rejected_by_supervisor_id` point at `intake_party_supervisors.id`, so
 * creating a fresh row for somebody who already has one would quietly detach
 * every approval they ever granted. Linking sets `user_id` on the record that
 * is already there.
 */
final readonly class SupervisorIdentityService
{
    private const ROLE = User::ROLE_CLASSIFICATION_SUPERVISOR;

    private const MODULE = 'starlink-intake';

    public function __construct(
        private AccountScopeResolver $scopes,
        private TelegramLinkService $telegramLinks,
        private IntakeIdentityLinkGuard $intakeIdentities,
        private AuditLogger $audit,
        private InviteCollisionGuard $collisions,
        private IntakeIdentityManagementAuthorizer $authorizer,
    ) {}

    /**
     * May this person open the supervisor identities page at all — any
     * Supervisor authority does. Every write asks again for its own.
     *
     * @throws InvalidArgumentException permission_denied
     */
    public function assertMayView(User $actor): void
    {
        $this->authorizer->authorizeView($actor, IntakeIdentityManagementAuthorizer::SUPERVISOR);
    }

    /** @throws InvalidArgumentException permission_denied */
    private function authorize(User $actor, bool $lifecycle = true, bool $classification = false, bool $telegram = false): void
    {
        $this->authorizer->authorize(
            $actor,
            IntakeIdentityManagementAuthorizer::SUPERVISOR,
            lifecycle: $lifecycle,
            assignment: $classification,
            telegram: $telegram,
        );
    }

    /**
     * Invite a supervisor for exactly one active classification.
     *
     * @param  array{email:string,name?:string|null,classification_id:int,telegram_chat_id?:string|null,intake_party_supervisor_id?:int|null,ttl_hours?:int|null}  $data
     * @return array{invite:UserInvite,provisioning:IntakeIdentityProvisioning,token:string}
     */
    public function invite(User $actor, array $data): array
    {
        // An invitation chooses the Classification, and a chat when one is
        // named — asked of the raw field so an unauthorised caller cannot learn
        // whether a chat id is taken.
        $this->authorize(
            $actor,
            classification: true,
            telegram: trim((string) ($data['telegram_chat_id'] ?? '')) !== '',
        );

        $classification = Classification::query()->find($data['classification_id']);
        if ($classification === null) {
            throw new InvalidArgumentException('classification_not_found');
        }
        if (! $classification->is_active) {
            throw new InvalidArgumentException('classification_inactive');
        }

        $email = InviteCollisionGuard::normalizeEmail($data['email']);
        $chatId = $this->normalisedChatId($data['telegram_chat_id'] ?? null);
        $adopt = $this->adoptableSupervisorId($data['intake_party_supervisor_id'] ?? null, $chatId, $classification->id);

        return DB::transaction(function () use ($actor, $data, $email, $classification, $chatId, $adopt): array {
            // One address, one person. A matching role is not evidence that it
            // is the same human — see InviteCollisionGuard.
            $this->collisions->assertInvitable($email, self::ROLE);
            $this->collisions->assertPendingInviteReplaceable(
                $email,
                ['role' => self::ROLE, 'telegram_chat_id' => $chatId],
                (bool) ($data['replace_pending'] ?? false),
            );

            $token = bin2hex(random_bytes(24));
            $invite = UserInvite::updateOrCreate(['email' => $email], [
                'name' => $data['name'] ?? explode('@', $email)[0],
                'role' => self::ROLE,
                'telegram_chat_id' => $chatId,
                'token_hash' => UserInvite::hashToken($token),
                'invited_by_user_id' => $actor->id,
                'expires_at' => now()->addHours(max(1, min(720, $data['ttl_hours'] ?? 168))),
                'accepted_at' => null,
                'accepted_user_id' => null,
            ]);

            IntakeIdentityProvisioning::query()->where('user_invite_id', $invite->id)->delete();
            $provisioning = IntakeIdentityProvisioning::create([
                'user_invite_id' => $invite->id,
                'role' => self::ROLE,
                'classification_id' => $classification->id,
                'intake_party_supervisor_id' => $adopt,
                'telegram_chat_id' => $chatId,
                'created_by_user_id' => $actor->id,
            ]);

            $this->audit->success(self::MODULE, 'supervisor.invited', $actor, [
                'invite_id' => $invite->id,
                'classification_id' => $classification->id,
                'adopts_supervisor_id' => $adopt,
            ]);

            return ['invite' => $invite, 'provisioning' => $provisioning, 'token' => $token];
        }, 3);
    }

    /**
     * Finish an accepted supervisor invitation, atomically and idempotently.
     */
    public function finalizeInvitation(IntakeIdentityProvisioning $provisioning, User $user): void
    {
        if ($provisioning->role !== self::ROLE) {
            return;
        }

        DB::transaction(function () use ($provisioning, $user): void {
            $locked = IntakeIdentityProvisioning::query()->lockForUpdate()->find($provisioning->id);
            if ($locked === null || $locked->isCompleted()) {
                return;
            }

            $canonical = User::query()->lockForUpdate()->findOrFail($user->id);
            if ($canonical->role !== self::ROLE) {
                throw new InvalidArgumentException('role_mismatch');
            }

            $classification = Classification::query()->lockForUpdate()->find($locked->classification_id);
            if ($classification === null || ! $classification->is_active) {
                throw new InvalidArgumentException('classification_inactive');
            }

            $this->replaceAssignment($canonical, $classification->id);
            $supervisor = $this->attachCompatibilityRow($canonical, $classification, $locked);

            $locked->forceFill([
                'completed_at' => now(),
                'completed_user_id' => $canonical->id,
                'intake_party_supervisor_id' => $supervisor->id,
            ])->save();

            $this->audit->success(self::MODULE, 'supervisor.assignment.created', $canonical, [
                'target_user_id' => $canonical->id,
                'classification_id' => $classification->id,
                'intake_party_supervisor_id' => $supervisor->id,
                'invite_id' => $locked->user_invite_id,
            ]);
        }, 3);
    }

    /**
     * Give a supervisor who has no compatibility record the one they should
     * have been given when their account was made.
     *
     * For the accounts provisioned before `attachCompatibilityRow` stopped
     * returning null. They hold the role and a valid assignment, they can read
     * their whole queue, and every decision is refused — with no route in any
     * surface that repairs it, because all of them start from a record.
     *
     * **Never adopts an existing unlinked record.** A record with no `user_id`
     * came from the Telegram era and may carry approvals granted by somebody
     * else entirely; nothing stored says which of them is this person. Matching
     * them is `linkExistingUser`, a deliberate act by an administrator who
     * knows. What this creates is provably new — a user with no record has
     * never approved anything, so there is no history to detach.
     *
     * @throws InvalidArgumentException with the same reason strings
     *                                  `/my-identity` reports
     */
    public function ensureCompatibilityRow(User $user): IntakePartySupervisor
    {
        if ($user->role !== self::ROLE) {
            throw new InvalidArgumentException('role_conflict');
        }
        if ($user->isDisabled()) {
            throw new InvalidArgumentException('account_disabled');
        }

        return DB::transaction(function () use ($user): IntakePartySupervisor {
            $canonical = User::query()->lockForUpdate()->findOrFail($user->id);

            $existing = IntakePartySupervisor::query()->where('user_id', $canonical->id)->first();
            if ($existing !== null) {
                return $existing;
            }

            $grants = UserScopeGrant::query()->where('user_id', $canonical->id)->get();
            if ($grants->isEmpty()) {
                throw new InvalidArgumentException('assignment_missing');
            }
            if ($grants->count() > 1) {
                throw new InvalidArgumentException('assignment_duplicate');
            }

            $classificationId = $grants->first()->classification_id;
            if ($classificationId === null) {
                throw new InvalidArgumentException('assignment_invalid');
            }

            $classification = Classification::query()->lockForUpdate()->find($classificationId);
            if ($classification === null || ! $classification->is_active) {
                throw new InvalidArgumentException('classification_inactive');
            }

            // Their real chat when they have one, so the bot recognises them
            // immediately; the reserved placeholder otherwise.
            $telegramId = $canonical->telegram_chat_id ?? 'pending:'.$canonical->id;

            // One Telegram id per classification is a unique index. If a record
            // already answers to this chat, it is a Telegram-era record for
            // this same person and adopting it is exactly what
            // `linkExistingUser` is for — say so rather than let the index
            // raise a constraint violation nobody can read.
            $taken = IntakePartySupervisor::query()
                ->where('classification_id', $classification->id)
                ->where('telegram_id', $telegramId)
                ->exists();
            if ($taken) {
                throw new InvalidArgumentException('supervisor_record_conflict');
            }

            $supervisor = new IntakePartySupervisor;
            $supervisor->forceFill([
                'user_id' => $canonical->id,
                'classification_id' => $classification->id,
                'name' => $canonical->name,
                'telegram_id' => $telegramId,
                'is_active' => true,
            ])->save();

            $this->audit->success(self::MODULE, 'supervisor.record.repaired', null, [
                'intake_party_supervisor_id' => $supervisor->id,
                'target_user_id' => $canonical->id,
                'classification_id' => $classification->id,
            ]);

            return $supervisor;
        }, 3);
    }

    /**
     * Link an existing platform user to an existing supervisor record.
     *
     * The record keeps its primary key, so every approval it is named in stays
     * attributed to it.
     */
    public function linkExistingUser(User $actor, int $supervisorId, int $userId): IntakePartySupervisor
    {
        $this->authorize($actor);
        // Linking writes the record's Classification onto the user, so linking
        // yourself would be choosing your own approval branch by another door.
        if ($userId === (int) $actor->getKey()) {
            throw new InvalidArgumentException('cannot_self');
        }

        return DB::transaction(function () use ($actor, $supervisorId, $userId): IntakePartySupervisor {
            $supervisor = IntakePartySupervisor::query()->lockForUpdate()->find($supervisorId);
            if ($supervisor === null) {
                throw new InvalidArgumentException('supervisor_not_found');
            }
            if ($supervisor->user_id !== null) {
                throw new InvalidArgumentException('supervisor_already_linked');
            }

            $user = User::query()->lockForUpdate()->find($userId);
            if ($user === null || $user->isDisabled()) {
                throw new InvalidArgumentException('user_not_found');
            }
            if ($user->role !== self::ROLE) {
                throw new InvalidArgumentException('role_conflict');
            }
            if (IntakePartySupervisor::query()->where('user_id', $user->id)->exists()) {
                throw new InvalidArgumentException('user_already_linked');
            }
            // Same rule as for a sender: the chat id must match exactly, because
            // it is the only thing that identifies this record as this person.
            if ($supervisor->telegram_id !== $user->telegram_chat_id) {
                throw new InvalidArgumentException('telegram_conflict');
            }
            if ($supervisor->classification_id === null) {
                throw new InvalidArgumentException('supervisor_classification_missing');
            }

            $supervisor->forceFill(['user_id' => $user->id])->save();
            // The record's own Classification, chosen when the record was made —
            // linking completes it rather than choosing one, so it needs only
            // the lifecycle key. Linking oneself is refused above.
            $this->replaceAssignment($user, (int) $supervisor->classification_id);

            $this->audit->success(self::MODULE, 'supervisor.user.linked', $actor, [
                'intake_party_supervisor_id' => $supervisor->id,
                'target_user_id' => $user->id,
                'classification_id' => $supervisor->classification_id,
            ]);

            return $supervisor->fresh();
        }, 3);
    }

    /**
     * Issue a fresh token for a pending supervisor invitation, keeping its
     * intent — the classification and the record it was going to adopt.
     *
     * @return array{invite:UserInvite,token:string}
     */
    public function resendInvite(User $actor, int $inviteId, ?int $ttlHours = null): array
    {
        $this->authorize($actor);

        return DB::transaction(function () use ($actor, $inviteId, $ttlHours): array {
            $provisioning = IntakeIdentityProvisioning::query()
                ->where('user_invite_id', $inviteId)->where('role', self::ROLE)
                ->lockForUpdate()->first();
            if ($provisioning === null || $provisioning->isCompleted()) {
                throw new InvalidArgumentException('invite_not_found');
            }

            $invite = UserInvite::query()->lockForUpdate()->find($inviteId);
            if ($invite === null || $invite->accepted_at !== null) {
                throw new InvalidArgumentException('invite_not_found');
            }

            $token = bin2hex(random_bytes(24));
            $invite->forceFill([
                'token_hash' => UserInvite::hashToken($token),
                'expires_at' => now()->addHours(max(1, min(720, $ttlHours ?? 168))),
            ])->save();

            $this->audit->success(self::MODULE, 'supervisor.invitation.resent', $actor, [
                'invite_id' => $invite->id,
                'classification_id' => $provisioning->classification_id,
            ]);

            return ['invite' => $invite, 'token' => $token];
        }, 3);
    }

    /**
     * Bind a chat to a linked supervisor, on both sides at once.
     *
     * `TelegramLinkService` stays the only writer of `users.telegram_chat_id`;
     * this adds the compatibility row's copy so the bot recognises the same
     * chat. One transaction, because a user linked to a chat the bot will not
     * answer is as broken as the reverse.
     *
     * The row is written first, then the user: `TelegramLinkService` moves
     * every other Intake row of this person to the same chat in the same
     * transaction (`IntakeIdentityLinkGuard::followUserChat()`), so all of
     * them, and the user, end on one chat.
     */
    public function linkTelegram(User $actor, int $supervisorId, string $rawChatId): IntakePartySupervisor
    {
        $this->authorize($actor, telegram: true);

        return DB::transaction(function () use ($actor, $supervisorId, $rawChatId): IntakePartySupervisor {
            $supervisor = IntakePartySupervisor::query()->lockForUpdate()->find($supervisorId);
            if ($supervisor === null) {
                throw new InvalidArgumentException('supervisor_not_found');
            }
            if ($supervisor->user_id === null) {
                throw new InvalidArgumentException('supervisor_not_linked');
            }

            $chatId = $this->telegramLinks->normalize($rawChatId);
            $user = User::query()->lockForUpdate()->findOrFail($supervisor->user_id);
            $supervisor->forceFill(['telegram_id' => $chatId])->save();
            $this->telegramLinks->link($actor, $user, $chatId);

            $this->audit->success(self::MODULE, 'supervisor.telegram.linked', $actor, [
                'intake_party_supervisor_id' => $supervisor->id,
                'target_user_id' => $user->id,
                'classification_id' => $supervisor->classification_id,
            ]);

            return $supervisor->fresh();
        }, 3);
    }

    /**
     * Detach the chat, leaving the record and its approval history intact.
     *
     * The compatibility row keeps its primary key; it just stops answering to a
     * chat, which is what revoking bot access means. `telegram_id` is NOT NULL,
     * so the reserved placeholder stands in — no real chat id can collide with
     * it and no matcher will ever match it.
     */
    public function unlinkTelegram(User $actor, int $supervisorId): IntakePartySupervisor
    {
        $this->authorize($actor, telegram: true);

        return DB::transaction(function () use ($actor, $supervisorId): IntakePartySupervisor {
            $supervisor = IntakePartySupervisor::query()->lockForUpdate()->find($supervisorId);
            if ($supervisor === null) {
                throw new InvalidArgumentException('supervisor_not_found');
            }
            if ($supervisor->user_id === null) {
                throw new InvalidArgumentException('supervisor_not_linked');
            }

            $user = User::query()->lockForUpdate()->findOrFail($supervisor->user_id);
            // The row first, for the reason given on linkTelegram().
            $supervisor->forceFill(['telegram_id' => 'pending:'.$user->id])->save();
            $this->telegramLinks->unlink($actor, $user);

            $this->audit->success(self::MODULE, 'supervisor.telegram.unlinked', $actor, [
                'intake_party_supervisor_id' => $supervisor->id,
                'target_user_id' => $user->id,
                'classification_id' => $supervisor->classification_id,
            ]);

            return $supervisor->fresh();
        }, 3);
    }

    /**
     * Take a supervisor off the rota, or put it back. Never delete.
     *
     * The record's primary key is what every approval it granted names. Its
     * platform user is disabled or re-enabled through the same act, so a
     * supervisor removed from Telegram cannot keep deciding on the web.
     *
     * Putting it back is refused while its user no longer matches it — a role
     * changed away from Supervisor, or a chat changed on the Users page while
     * the record was off the rota. An inactive record constrains nothing, which
     * is what makes those generic changes legal; reactivating is where the two
     * sides have to agree again.
     */
    public function setActive(User $actor, int $supervisorId, bool $active): IntakePartySupervisor
    {
        $this->authorize($actor);

        return DB::transaction(function () use ($actor, $supervisorId, $active): IntakePartySupervisor {
            $supervisor = IntakePartySupervisor::query()->lockForUpdate()->find($supervisorId);
            if ($supervisor === null) {
                throw new InvalidArgumentException('supervisor_not_found');
            }

            $user = $supervisor->user_id === null ? null : User::query()->lockForUpdate()->find($supervisor->user_id);
            $conflict = $active && ! $supervisor->is_active && $user !== null
                ? $this->intakeIdentities->activationConflict(IntakeIdentityLinkGuard::SUPERVISOR, $supervisor->telegram_id, $user)
                : null;
            if ($conflict !== null) {
                throw new InvalidArgumentException($conflict);
            }

            $supervisor->forceFill(['is_active' => $active])->save();

            if ($supervisor->user_id !== null) {
                // Only the disabled flag, and only for this record's own user.
                // No password, no TOTP, no recovery code, no other role.
                $user?->forceFill(['disabled_at' => $active ? null : now()])->save();
            }

            $this->audit->success(
                self::MODULE,
                $active ? 'supervisor.reactivated' : 'supervisor.disabled',
                $actor,
                [
                    'intake_party_supervisor_id' => $supervisor->id,
                    'target_user_id' => $supervisor->user_id,
                    'classification_id' => $supervisor->classification_id,
                ],
            );

            return $supervisor->fresh();
        }, 3);
    }

    public function assignClassification(User $actor, int $supervisorId, int $classificationId): IntakePartySupervisor
    {
        $this->authorize($actor, lifecycle: false, classification: true);

        /*
         * Nobody chooses the branch their own approvals are for. The key is
         * global — its holder may move any Supervisor anywhere — so a holder who
         * is a Supervisor could otherwise hand themselves approval authority over
         * any Classification in one call. An administrator is never a
         * Supervisor's user (the role is exclusive), so this costs no existing
         * manager anything. Refused and audited before the transaction, and
         * checked again under the lock.
         */
        if ((int) IntakePartySupervisor::query()->whereKey($supervisorId)->value('user_id') === (int) $actor->getKey()) {
            $this->audit->denied(self::MODULE, 'supervisor.classification.change_refused', $actor, [
                'intake_party_supervisor_id' => $supervisorId,
                'classification_id' => $classificationId,
                'reason' => 'cannot_self',
            ]);
            throw new InvalidArgumentException('cannot_self');
        }

        return DB::transaction(function () use ($actor, $supervisorId, $classificationId): IntakePartySupervisor {
            $this->authorize($actor, lifecycle: false, classification: true);
            $supervisor = IntakePartySupervisor::query()->lockForUpdate()->find($supervisorId);
            $classification = Classification::query()->lockForUpdate()->find($classificationId);
            if ($supervisor === null) {
                throw new InvalidArgumentException('supervisor_not_found');
            }
            if ($supervisor->user_id !== null && (int) $supervisor->user_id === (int) $actor->getKey()) {
                throw new InvalidArgumentException('cannot_self');
            }
            if ($classification === null || ! $classification->is_active) {
                throw new InvalidArgumentException('classification_inactive');
            }

            $previous = $supervisor->classification_id;
            $supervisor->forceFill(['classification_id' => $classification->id])->save();
            if ($supervisor->user_id !== null) {
                $user = User::query()->lockForUpdate()->findOrFail($supervisor->user_id);
                $this->replaceAssignment($user, $classification->id);
            }
            $this->audit->success(self::MODULE, 'supervisor.classification.changed', $actor, [
                'intake_party_supervisor_id' => $supervisor->id,
                'previous_classification_id' => $previous,
                'classification_id' => $classification->id,
            ]);

            return $supervisor->fresh();
        }, 3);
    }

    /** @return array<string,mixed> */
    public function deletionImpact(User $actor, int $supervisorId): array
    {
        $this->authorize($actor);
        $supervisor = IntakePartySupervisor::query()->with('user')->find($supervisorId);
        if ($supervisor === null) {
            throw new InvalidArgumentException('supervisor_not_found');
        }

        $decisions = IntakeSubmission::withTrashed()->where(function ($query) use ($supervisor): void {
            $query->where('approved_by_supervisor_id', $supervisor->id)
                ->orWhere('rejected_by_supervisor_id', $supervisor->id);
        })->count();
        $ownRequests = $supervisor->user_id === null ? 0 : IntakeSubmission::withTrashed()
            ->where('created_by_user_id', $supervisor->user_id)->count();
        $mailActivity = $supervisor->user_id === null ? 0 : CodeRequestLog::query()
            ->where('user_id', $supervisor->user_id)->count();
        $blockers = array_values(array_filter([
            $decisions > 0 ? ['type' => 'approval_decisions', 'count' => $decisions] : null,
            $ownRequests > 0 ? ['type' => 'submissions', 'count' => $ownRequests] : null,
            $mailActivity > 0 ? ['type' => 'code_requests', 'count' => $mailActivity] : null,
        ]));

        $dedicatedUser = $supervisor->user !== null
            && $supervisor->user->role === self::ROLE
            && ! $supervisor->user->is_admin
            && ! IntakeOperator::query()->where('user_id', $supervisor->user->id)->exists()
            && ! IntakeSender::query()->where('user_id', $supervisor->user->id)->exists();

        return [
            'person' => ['id' => $supervisor->id, 'name' => $supervisor->user?->name ?? $supervisor->name, 'email' => $supervisor->user?->email],
            'can_hard_delete' => $blockers === [],
            'blockers' => $blockers,
            'removes' => array_values(array_filter([
                'supervisor_profile',
                'classification_grant',
                $dedicatedUser ? 'telegram_link' : null,
                $dedicatedUser ? 'explicit_permissions' : null,
                $dedicatedUser ? 'dedicated_platform_user' : null,
            ])),
            'dedicated_user' => $dedicatedUser,
        ];
    }

    public function hardDelete(User $actor, int $supervisorId): void
    {
        $this->authorize($actor);

        $blockers = DB::transaction(function () use ($actor, $supervisorId): ?array {
            $supervisor = IntakePartySupervisor::query()->lockForUpdate()->find($supervisorId);
            if ($supervisor === null) {
                throw new InvalidArgumentException('supervisor_not_found');
            }
            $impact = $this->deletionImpact($actor, $supervisorId);
            if (! $impact['can_hard_delete']) {
                return $impact['blockers'];
            }

            $user = $supervisor->user_id === null ? null : User::query()->lockForUpdate()->find($supervisor->user_id);
            $dedicatedUser = (bool) ($impact['dedicated_user'] ?? false);
            if ($user !== null) {
                UserScopeGrant::query()->where('user_id', $user->id)->whereNotNull('classification_id')->delete();
            }
            if ($user !== null && $dedicatedUser) {
                TelegramUser::query()->where('user_id', $user->id)->delete();
                PlatformUserPermission::query()->where('user_id', $user->id)->delete();
                $user->tokens()->delete();
            }
            $supervisor->forceFill(['user_id' => null])->save();

            $supervisor->deleteUnreferenced();
            if ($user !== null && $dedicatedUser) {
                $user->delete();
            }
            $this->audit->success(self::MODULE, 'supervisor.deleted', $actor, [
                'intake_party_supervisor_id' => $supervisorId,
                'target_user_id' => $user?->id,
            ]);

            return null;
        }, 3);

        if ($blockers !== null) {
            $this->audit->denied(self::MODULE, 'supervisor.delete_blocked', $actor, [
                'intake_party_supervisor_id' => $supervisorId,
                'blockers' => $blockers,
            ]);
            throw new InvalidArgumentException('supervisor_delete_blocked');
        }
    }

    /**
     * Give an existing supervisor exactly the scope their branch needs.
     *
     * The canonical provisioning step, exposed so the Classification page's
     * "Add Supervisor" grants the SAME authority the invitation flow does
     * rather than growing a second permissions system beside it. Creating the
     * identity record alone left the person unable to decide anything:
     * `SupervisorApprovalController` resolves the branch from
     * `user_scope_grants` and refuses without one.
     *
     * Authorisation belongs to the caller — `ClassificationIntakeConfigService`
     * has already required `master-data.classifications.manage`, and
     * `IntakeIdentityManagementAuthorizer` is the gate for the invitation surface.
     * What is fixed here is WHAT gets granted: one classification-level grant
     * and nothing else. No role change, no admin flag, no explicit permission,
     * no entity or place scope.
     *
     * Idempotent. A user already carrying exactly this grant keeps it, because
     * the resolver fails closed on a duplicated assignment — a second row would
     * lock them out rather than widen anything.
     *
     * @throws InvalidArgumentException role_conflict, classification_inactive
     */
    public function provisionClassificationScope(User $user, int $classificationId): void
    {
        if ($user->role !== self::ROLE) {
            throw new InvalidArgumentException('role_conflict');
        }
        if ($user->isDisabled()) {
            throw new InvalidArgumentException('account_disabled');
        }

        $classification = Classification::query()->find($classificationId);
        if ($classification === null || ! $classification->is_active) {
            throw new InvalidArgumentException('classification_inactive');
        }

        $grants = UserScopeGrant::query()->where('user_id', $user->id)->get();
        $alreadyExact = $grants->count() === 1
            && (int) $grants->first()->classification_id === $classificationId
            && $grants->first()->entity_id === null
            && $grants->first()->distribution_place_id === null;

        if ($alreadyExact) {
            $this->scopes->forget($user);

            return;
        }

        $this->replaceAssignment($user, $classificationId);
    }

    // ---- internals -------------------------------------------------------------

    private function replaceAssignment(User $user, int $classificationId): void
    {
        UserScopeGrant::query()->where('user_id', $user->id)->delete();
        (new UserScopeGrant)->forceFill([
            'user_id' => $user->id,
            'classification_id' => $classificationId,
            'granted_at' => now(),
        ])->save();

        $this->scopes->forget($user);
    }

    /**
     * Adopt the existing supervisor row, or create the first one.
     *
     * Never replaces: a row named by a historical approval keeps its id.
     *
     * Always returns one. It used to return null when neither the invitation
     * nor the user carried a Telegram chat id, on the reasoning that there was
     * nothing for the bot to route to — which was true, and beside the point.
     * Approval authority is attributed to this row's primary key
     * (`intake_submissions.approved_by_supervisor_id`), so a supervisor without
     * one can read their whole queue and decide nothing in it, permanently:
     * `linkExistingUser` needs a record to link, `linkTelegram` needs one to
     * bind, and the admin create route demands a real chat id. There was no
     * repair path from any surface, and the only symptom was a banner saying
     * the account was unfinished.
     *
     * A sender in the same position has always been given the row with a
     * reserved placeholder id. This now does the same, and the bot is no more
     * reachable than before: the placeholder is not a chat id and no matcher
     * accepts it.
     */
    private function attachCompatibilityRow(
        User $user,
        Classification $classification,
        IntakeIdentityProvisioning $provisioning,
    ): IntakePartySupervisor {
        $supervisor = $provisioning->intake_party_supervisor_id !== null
            ? IntakePartySupervisor::query()->lockForUpdate()->find($provisioning->intake_party_supervisor_id)
            : null;

        if ($supervisor === null && $provisioning->telegram_chat_id !== null) {
            $supervisor = IntakePartySupervisor::query()->lockForUpdate()
                ->where('classification_id', $classification->id)
                ->where('telegram_id', $provisioning->telegram_chat_id)->first();
        }

        // And the row this person already has. `intake_supervisors_user_unique`
        // allows one per user, so a second invitation has to adopt it rather
        // than build a second beside it — which the index refused as a
        // QueryException, degrading acceptance to `provisioning_failed`.
        // `ensureCompatibilityRow` above already resolves by user; this did not.
        if ($supervisor === null) {
            $supervisor = IntakePartySupervisor::query()->lockForUpdate()
                ->where('user_id', $user->id)->first();
        }

        if ($supervisor !== null && $supervisor->user_id !== null && (int) $supervisor->user_id !== $user->id) {
            throw new InvalidArgumentException('supervisor_already_linked');
        }

        $supervisor ??= new IntakePartySupervisor;
        $supervisor->forceFill([
            'user_id' => $user->id,
            'classification_id' => $classification->id,
            'name' => $supervisor->name ?? $user->name,
            /*
             * The person's chat, never the row's old one: an adopted row kept
             * the chat it was typed with while its user held another, and that
             * old phone went on answering as the Supervisor. The invitation's
             * chat stands in until acceptance links it to the user, which
             * moves every row of theirs onto it; the placeholder (the bot's
             * own unique key cannot be null) until a chat is bound.
             */
            'telegram_id' => $user->telegram_chat_id
                ?? $provisioning->telegram_chat_id
                ?? 'pending:'.$user->id,
            'is_active' => true,
            'added_by_user_id' => $supervisor->added_by_user_id ?? $provisioning->created_by_user_id,
        ])->save();

        return $supervisor;
    }

    private function normalisedChatId(?string $raw): ?string
    {
        if ($raw === null || trim($raw) === '') {
            return null;
        }

        $chatId = $this->telegramLinks->normalize($raw);
        if (User::query()->where('telegram_chat_id', $chatId)->exists()) {
            throw new InvalidArgumentException(TelegramLinkService::ERR_DUPLICATE);
        }

        return $chatId;
    }

    private function adoptableSupervisorId(?int $explicitId, ?string $chatId, int $classificationId): ?int
    {
        $supervisor = $explicitId !== null
            ? IntakePartySupervisor::query()->find($explicitId)
            : ($chatId === null ? null : IntakePartySupervisor::query()
                ->where('classification_id', $classificationId)->where('telegram_id', $chatId)->first());

        if ($supervisor === null) {
            return null;
        }
        if ((int) $supervisor->classification_id !== $classificationId) {
            throw new InvalidArgumentException('supervisor_outside_classification');
        }
        if ($supervisor->user_id !== null) {
            throw new InvalidArgumentException('supervisor_already_linked');
        }

        return $supervisor->id;
    }
}
