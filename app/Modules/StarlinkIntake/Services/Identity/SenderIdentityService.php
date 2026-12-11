<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\Identity;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\Accounts\Services\AccountScopeResolver;
use App\Modules\Accounts\Services\UserAssignmentService;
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
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Inviting, linking and re-homing a Sender.
 *
 * A Sender is a platform user with role `sender`, one or more entity-level
 * assignments, and an `intake_senders` compatibility row. Those facts are
 * written together or not at all.
 *
 * Two rules run through everything here.
 *
 * **The client never names the role, and a supervisor never names the
 * classification.** Role is a constant in this file. An admin or employee picks
 * a classification and an entity inside it; a classification supervisor gets
 * its classification from its own assignment and may only pick an entity within
 * it. A forged classification or a foreign entity is refused by re-reading both
 * records server-side, never by trusting what arrived.
 *
 * **Identity is matched by chat id or not at all.** `users.telegram_chat_id` is
 * unique, administrator-set, and the only key `LookupIdentityResolver` accepts.
 * Nothing here matches on a label, a display name, an email resemblance or a
 * Telegram username — a name is chosen by its owner and is not evidence.
 */
final readonly class SenderIdentityService
{
    /** Forced on every invitation this service creates. Never an input. */
    private const ROLE = User::ROLE_SENDER;

    private const MODULE = 'starlink-intake';

    public function __construct(
        private UserAssignmentService $assignments,
        private AccountScopeResolver $scopes,
        private TelegramLinkService $telegramLinks,
        private IntakeIdentityLinkGuard $intakeIdentities,
        private IntakeIdentityManagementAuthorizer $authorizer,
        private AuditLogger $audit,
        private SenderEntityAssignmentValidator $entityAssignments,
        private InviteCollisionGuard $collisions,
    ) {}

    // ---- authorisation -------------------------------------------------------

    /**
     * The classification this actor may act inside, or null for "any" — after
     * checking the authorities the act needs.
     *
     * A Sender's lifecycle (`senders.manage`), branches (`senders.entities.manage`)
     * and Telegram chat are separate keys, decided by
     * `IntakeIdentityManagementAuthorizer`; each method names the ones it
     * uses, and a compound act — an invitation names branches and may name a
     * chat — names all of them.
     *
     * Whoever passes is then bounded the same way as before the split: a
     * classification supervisor is pinned to its own assignment, and an
     * assignment that is missing, duplicated, at the wrong level or pointing
     * at a deactivated record fails closed — it does not silently widen to
     * "any". Anybody else works anywhere.
     *
     * @throws InvalidArgumentException permission_denied | assignment_invalid
     */
    public function actingClassificationId(
        User $actor,
        bool $lifecycle = true,
        bool $entities = false,
        bool $telegram = false,
    ): ?int {
        $this->authorizer->authorize(
            $actor,
            IntakeIdentityManagementAuthorizer::SENDER,
            lifecycle: $lifecycle,
            assignment: $entities,
            telegram: $telegram,
        );

        return $this->boundClassificationId($actor);
    }

    /**
     * The same bound for READING the sender workspace, which any Sender
     * authority opens: somebody who may only assign branches still has to see
     * whom they are assigning.
     *
     * @throws InvalidArgumentException permission_denied | assignment_invalid
     */
    public function viewingClassificationId(User $actor): ?int
    {
        $this->authorizer->authorizeView($actor, IntakeIdentityManagementAuthorizer::SENDER);

        return $this->boundClassificationId($actor);
    }

    /**
     * Nobody changes where their own Sender identity acts.
     *
     * The keys are held by people who are not Senders — an administrator, an
     * employee, a supervisor — so this costs none of them anything. It stops
     * the one person it can: a Sender handed a Sender key by name widening the
     * branches they may file for, or linking themselves to another record.
     *
     * @throws InvalidArgumentException cannot_self
     */
    private function refuseOwnIdentity(User $actor, int|string|null $userId): void
    {
        if ($userId !== null && (int) $userId === (int) $actor->getKey()) {
            throw new InvalidArgumentException('cannot_self');
        }
    }

    /** @throws InvalidArgumentException assignment_invalid */
    private function boundClassificationId(User $actor): ?int
    {
        if ($actor->role !== User::ROLE_CLASSIFICATION_SUPERVISOR) {
            return null;
        }

        $classificationId = $this->assignments->classificationIdFor($actor);
        if ($classificationId === null) {
            throw new InvalidArgumentException('assignment_invalid');
        }

        return $classificationId;
    }

    // ---- invitation ----------------------------------------------------------

    /**
     * Create a sender invitation and record what acceptance must finish.
     *
     * Returns the plaintext token exactly once, to the caller, so it can be
     * handed to the invitee. It is never stored, logged or audited — only its
     * hash reaches the database.
     *
     * @param  array{email:string,name?:string|null,entity_ids:list<int>,classification_id?:int|null,telegram_chat_id?:string|null,ttl_hours?:int|null}  $data
     * @return array{invite:UserInvite,provisioning:IntakeIdentityProvisioning,token:string}
     */
    public function invite(User $actor, array $data): array
    {
        // An invitation chooses branches, and a chat when one is named. Asked
        // of the raw field, before it is normalised: an unauthorised caller
        // must not learn from the answer whether a chat id is already taken.
        $namesChat = trim((string) ($data['telegram_chat_id'] ?? '')) !== '';
        $bound = $this->actingClassificationId($actor, entities: true, telegram: $namesChat);

        $entityIds = array_values(array_unique(array_map(
            'intval',
            $data['entity_ids'] ?? (isset($data['entity_id']) ? [$data['entity_id']] : []),
        )));
        if ($entityIds === []) {
            throw new InvalidArgumentException('entity_not_found');
        }

        $email = InviteCollisionGuard::normalizeEmail($data['email']);
        $telegramChatId = $this->normalisedChatId($data['telegram_chat_id'] ?? null);

        $replacePending = (bool) ($data['replace_pending'] ?? false);

        return DB::transaction(function () use ($actor, $bound, $data, $email, $entityIds, $telegramChatId, $replacePending, $namesChat): array {
            $currentBound = $this->actingClassificationId($actor, entities: true, telegram: $namesChat);
            if ($currentBound !== $bound) {
                throw new InvalidArgumentException('permission_denied');
            }
            $expectedClassificationId = $currentBound === null && isset($data['classification_id'])
                ? (int) $data['classification_id']
                : null;
            $set = $this->entityAssignments->validate(
                $entityIds,
                $currentBound,
                $expectedClassificationId,
                true,
            );
            $entityIds = $set['entity_ids'];
            $classification = $set['classification'];
            $entity = $this->entityAssignments->primaryEntity($set);

            // After validation, because the collision check compares the branch
            // this invitation resolves to, not the ids a client happened to send.
            $this->assertEmailIsInvitable($email, (int) $classification->id, $entityIds, $replacePending);

            $token = bin2hex(random_bytes(24));
            $invite = UserInvite::updateOrCreate(['email' => $email], [
                'name' => $data['name'] ?? explode('@', $email)[0],
                // The role is this service's constant. A payload cannot reach it.
                'role' => self::ROLE,
                'telegram_chat_id' => $telegramChatId,
                'token_hash' => UserInvite::hashToken($token),
                'invited_by_user_id' => $actor->id,
                'expires_at' => now()->addHours($this->ttl($data['ttl_hours'] ?? null)),
                'accepted_at' => null,
                'accepted_user_id' => null,
            ]);

            // Re-inviting the same address replaces the pending intent rather
            // than leaving two rows disagreeing about where they land.
            IntakeIdentityProvisioning::query()->where('user_invite_id', $invite->id)->delete();
            $provisioning = IntakeIdentityProvisioning::create([
                'user_invite_id' => $invite->id,
                'role' => self::ROLE,
                'classification_id' => $classification->id,
                'entity_id' => $entity->id,
                'entity_ids' => $entityIds,
                'intake_sender_id' => $this->adoptableSenderId($telegramChatId),
                'telegram_chat_id' => $telegramChatId,
                'created_by_user_id' => $actor->id,
            ]);

            $this->audit->success(self::MODULE, 'sender.invited', $actor, [
                'invite_id' => $invite->id,
                'classification_id' => $classification->id,
                'entity_ids' => $entityIds,
                'adopts_sender_id' => $provisioning->intake_sender_id,
            ]);

            return ['invite' => $invite, 'provisioning' => $provisioning, 'token' => $token];
        }, 3);
    }

    /**
     * Issue a fresh token for a pending invitation, keeping its intent.
     *
     * @return array{invite:UserInvite,token:string}
     */
    public function resendInvite(User $actor, int $inviteId, ?int $ttlHours = null): array
    {
        $bound = $this->actingClassificationId($actor);

        return DB::transaction(function () use ($actor, $inviteId, $ttlHours, $bound): array {
            $provisioning = IntakeIdentityProvisioning::query()
                ->where('user_invite_id', $inviteId)->where('role', self::ROLE)
                ->lockForUpdate()->first();
            if ($provisioning === null || $provisioning->isCompleted()) {
                throw new InvalidArgumentException('invite_not_found');
            }
            if ($bound !== null && (int) $provisioning->classification_id !== $bound) {
                // Non-enumerating: a supervisor learns nothing about another
                // classification's invitations.
                throw new InvalidArgumentException('invite_not_found');
            }

            $invite = UserInvite::query()->lockForUpdate()->find($inviteId);
            if ($invite === null || $invite->accepted_at !== null) {
                throw new InvalidArgumentException('invite_not_found');
            }

            $token = bin2hex(random_bytes(24));
            $invite->forceFill([
                'token_hash' => UserInvite::hashToken($token),
                'expires_at' => now()->addHours($this->ttl($ttlHours)),
            ])->save();

            $this->audit->success(self::MODULE, 'sender.invitation.resent', $actor, [
                'invite_id' => $invite->id,
                'classification_id' => $provisioning->classification_id,
            ]);

            return ['invite' => $invite, 'token' => $token];
        }, 3);
    }

    // ---- acceptance ----------------------------------------------------------

    /**
     * Finish what the invitation started, atomically.
     *
     * Called from the invitation-acceptance pipeline once the token has been
     * validated and the user row exists. Everything below happens in one
     * transaction: the assignment, the compatibility row and the Telegram link
     * arrive together or none of them does, so there is no state where a sender
     * holds an entity grant with no `intake_senders` row, or the reverse.
     *
     * Idempotent. A replayed acceptance finds `completed_at` set and returns.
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

            $set = $this->entityAssignments->validate(
                $locked->entity_ids ?: [$locked->entity_id],
                null,
                $locked->classification_id,
                true,
            );
            $entity = $this->entityAssignments->primaryEntity($set, $locked->entity_id);
            $classification = $set['classification'];

            $this->syncGrants($canonical, $set, $locked->created_by_user_id);
            $sender = $this->upsertCompatibilityRow($canonical, $entity, $classification, $locked);

            $locked->forceFill([
                'completed_at' => now(),
                'completed_user_id' => $canonical->id,
                'intake_sender_id' => $sender->id,
            ])->save();

            $this->audit->success(self::MODULE, 'sender.user.linked', $canonical, [
                'target_user_id' => $canonical->id,
                'intake_sender_id' => $sender->id,
                'classification_id' => $classification->id,
                'entity_id' => $entity->id,
                'invite_id' => $locked->user_invite_id,
            ]);
        }, 3);
    }

    // ---- adding somebody who already has an account ----------------------------

    /** How many people one search may name. A selector, not a directory. */
    private const ELIGIBLE_LIMIT = 25;

    /** Shorter than this is not a search, and would list the table. */
    private const ELIGIBLE_MIN_TERM = 2;

    /**
     * Give an EXISTING platform user access to one or more branches as a Sender.
     *
     * The path the product was missing. Inviting somebody who already has an
     * account is refused on purpose — `email_belongs_to_existing_account` says
     * "extend that person's access instead" — and until now nothing did that,
     * so an operator either hunted through the list or made a second account
     * for one person.
     *
     * Nothing about the account is touched: no invitation, no password, no
     * `password_set_at`, no two-factor, no Telegram binding, and above all no
     * role. `users.role` is exclusive and has no neutral value, so promoting
     * somebody into a Sender as a side effect of adding them to a branch would
     * silently take away whatever they were. A different role is a refusal here
     * and a deliberate, audited act on the Users page.
     *
     * Additive throughout: `addEntityAssignment()` per branch, so a person who
     * already serves one keeps it.
     *
     * @param  list<int>  $entityIds
     * @return array{sender:IntakeSender,added_entity_ids:list<int>,already_present:bool}
     *
     * @throws InvalidArgumentException permission_denied | user_not_found | user_role_conflict | entity_not_found | entities_must_share_classification
     */
    public function addExistingUser(User $actor, int $userId, array $entityIds, ?int $classificationId = null): array
    {
        $bound = $this->actingClassificationId($actor, entities: true);
        $this->refuseOwnIdentity($actor, $userId);

        $entityIds = array_values(array_unique(array_map('intval', $entityIds)));
        if ($entityIds === []) {
            throw new InvalidArgumentException('entity_not_found');
        }

        return DB::transaction(function () use ($actor, $bound, $userId, $entityIds, $classificationId): array {
            $currentBound = $this->actingClassificationId($actor, entities: true);
            if ($currentBound !== $bound) {
                throw new InvalidArgumentException('permission_denied');
            }

            $set = $this->entityAssignments->validate(
                $entityIds,
                $currentBound,
                $currentBound === null ? $classificationId : null,
                true,
            );
            $classification = $set['classification'];
            $entity = $this->entityAssignments->primaryEntity($set);

            $user = User::query()->lockForUpdate()->find($userId);
            // A disabled account and a missing one answer the same way: this
            // endpoint must not become a way to test which ids exist.
            if ($user === null || $user->isDisabled()) {
                throw new InvalidArgumentException('user_not_found');
            }
            if ($user->role !== self::ROLE) {
                throw new InvalidArgumentException('user_role_conflict');
            }

            $existing = IntakeSender::query()->lockForUpdate()->where('user_id', $user->getKey())->first();
            if ($existing !== null && (int) $existing->classification_id !== (int) $classification->getKey()) {
                // A sender's branches all live under one Classification —
                // `SenderEntityAssignmentValidator`'s rule, enforced here too
                // because the person's EXISTING row is not in the set it sees.
                throw new InvalidArgumentException('entities_must_share_classification');
            }

            $held = UserScopeGrant::query()
                ->where('user_id', $user->getKey())
                ->whereNotNull('entity_id')
                ->lockForUpdate()
                ->pluck('entity_id')
                ->map(fn ($id): int => (int) $id)
                ->all();
            $missing = array_values(array_diff($set['entity_ids'], $held));

            $sender = $this->compatibilityRow(
                $user,
                $entity,
                $classification,
                $existing?->getKey(),
                $user->telegram_chat_id,
                $actor->getKey(),
            );

            // The canonical additive grant, one branch at a time — the same
            // call the roster import uses, so the audit trail and the
            // idempotency come from one place.
            foreach ($missing as $entityId) {
                $this->addEntityAssignment($actor, (int) $sender->getKey(), $entityId);
            }

            $this->audit->success(self::MODULE, 'sender.existing_user_added', $actor, [
                'target_user_id' => $user->getKey(),
                'intake_sender_id' => $sender->getKey(),
                'classification_id' => $classification->getKey(),
                'entity_ids' => $set['entity_ids'],
                'added_entity_ids' => $missing,
            ]);

            return [
                'sender' => $sender->fresh(),
                'added_entity_ids' => $missing,
                // Nothing was added and they were already a sender here: the
                // caller says so rather than reporting a change it did not make.
                'already_present' => $missing === [] && $existing !== null,
            ];
        }, 3);
    }

    /**
     * The people this actor could add, for the selector.
     *
     * Eligible only. Listing the ineligible with a reason would be friendlier
     * and would also hand a classification supervisor a searchable index of
     * every user on the platform — which is the exact grant this whole surface
     * exists to avoid. A term is required and bounded for the same reason.
     *
     * Somebody who is already a sender ELSEWHERE is filtered out for a bound
     * supervisor: they are not addable to this branch, and their existence is
     * not this supervisor's business.
     *
     * @return list<array{id:int,name:string,email:string,already_sender:bool,entity_count:int}>
     *
     * @throws InvalidArgumentException permission_denied | search_too_short
     */
    public function eligibleUsers(User $actor, string $search): array
    {
        // It serves exactly one act — adding an existing user — so it asks
        // what that act asks.
        $bound = $this->actingClassificationId($actor, entities: true);

        $term = trim($search);
        if (mb_strlen($term) < self::ELIGIBLE_MIN_TERM) {
            throw new InvalidArgumentException('search_too_short');
        }

        // A `%` or `_` in the term is a character, not a wildcard: `__` must not
        // match every name of two letters or more and turn the selector into
        // the directory it exists to avoid. `!` escapes on both drivers.
        $like = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $term).'%';
        $candidates = User::query()
            ->where('role', self::ROLE)
            ->whereNull('disabled_at')
            ->where(fn ($q) => $q->whereRaw("name LIKE ? ESCAPE '!'", [$like])->orWhereRaw("email LIKE ? ESCAPE '!'", [$like]))
            ->orderBy('name')
            ->limit(self::ELIGIBLE_LIMIT)
            ->get(['id', 'name', 'email']);

        $ids = $candidates->pluck('id')->all();
        $senders = IntakeSender::query()
            ->whereIn('user_id', $ids)
            ->get(['user_id', 'classification_id'])
            ->keyBy('user_id');
        $grants = UserScopeGrant::query()
            ->whereIn('user_id', $ids)
            ->whereNotNull('entity_id')
            ->get(['user_id'])
            ->countBy('user_id');

        $out = [];
        foreach ($candidates as $candidate) {
            $sender = $senders->get($candidate->id);
            if ($sender !== null && $bound !== null && (int) $sender->classification_id !== $bound) {
                continue;
            }

            $out[] = [
                'id' => (int) $candidate->id,
                'name' => (string) $candidate->name,
                'email' => (string) $candidate->email,
                'already_sender' => $sender !== null,
                'entity_count' => (int) ($grants[$candidate->id] ?? 0),
            ];
        }

        return $out;
    }

    // ---- entity assignment ----------------------------------------------------

    /**
     * Move a sender to an entity, or give an unassigned one its first.
     *
     * Both sides move together under a lock: the compatibility row's
     * `entity_id` and the user's single entity-level grant. There is no instant
     * where the sender holds two valid assignments, which is what a concurrent
     * reassignment would otherwise produce.
     */
    /**
     * Add one more Entity to a sender, without disturbing the ones they hold.
     *
     * `assignEntity()` below *replaces*: it deletes every grant and writes one.
     * That was correct while a sender belonged to exactly one branch and is
     * destructive now — using it to add a second branch silently removes the
     * first, and the only symptom is a sender who can no longer file for
     * somewhere they filed yesterday.
     *
     * Idempotent through `firstOrCreate` on the scope key, so adding a branch
     * somebody already has changes nothing and keeps the original grant date.
     * The unique index is the real guard; this is what stops the caller having
     * to catch it.
     *
     * @throws InvalidArgumentException
     */
    public function addEntityAssignment(User $actor, int $senderId, int $entityId): IntakeSender
    {
        // `actingClassificationId()` is the permission check as well as the
        // scope: it throws `permission_denied` without
        // `senders.entities.manage`, and pins a supervisor to their own
        // branch. Same call every other method here opens with, so
        // authorisation cannot drift between them.
        $bound = $this->actingClassificationId($actor, lifecycle: false, entities: true);

        return DB::transaction(function () use ($actor, $senderId, $entityId, $bound): IntakeSender {
            $sender = IntakeSender::query()->lockForUpdate()->find($senderId);
            if ($sender === null || ($bound !== null && (int) $sender->classification_id !== $bound)) {
                throw new InvalidArgumentException('sender_not_found');
            }
            $this->refuseOwnIdentity($actor, $sender->user_id);
            if ($sender->user_id === null) {
                // An unlinked row is an allow-list line. There is no platform
                // user to grant anything to, and inventing one would be
                // inventing an authorisation.
                throw new InvalidArgumentException('sender_not_linked');
            }

            $user = User::query()->lockForUpdate()->findOrFail($sender->user_id);
            $existingIds = UserScopeGrant::query()
                ->where('user_id', $user->id)
                ->whereNotNull('entity_id')
                ->lockForUpdate()
                ->pluck('entity_id')
                ->map(fn ($id): int => (int) $id)
                ->all();
            $set = $this->entityAssignments->validate(
                [...$existingIds, $entityId],
                $bound,
                $sender->classification_id,
                true,
            );
            $entity = $set['entities']->get($entityId)
                ?? throw new InvalidArgumentException('entity_not_found');
            $classification = $set['classification'];

            UserScopeGrant::query()->firstOrCreate(
                ['user_id' => $user->getKey(), 'scope_key' => 'e:'.$entity->getKey()],
                ['entity_id' => $entity->getKey(), 'granted_at' => now(), 'granted_by_user_id' => $actor->getKey()],
            );

            // The compatibility row keeps naming one Entity, and it must name
            // one the sender actually holds. Only filled when it is empty —
            // repointing it would move where an unlinked future request lands.
            if ($sender->entity_id === null) {
                $sender->forceFill([
                    'entity_id' => $entity->getKey(),
                    'classification_id' => $classification->getKey(),
                ])->save();
            }

            $this->scopes->forget($user);

            $this->audit->success(self::MODULE, 'sender.entity.added', $actor, [
                'intake_sender_id' => $sender->getKey(),
                'target_user_id' => $user->getKey(),
                'entity_id' => $entity->getKey(),
                'classification_id' => $classification->getKey(),
            ]);

            return $sender->fresh();
        }, 3);
    }

    /** Replace the complete canonical Entity-grant set atomically. */
    public function syncEntityAssignments(User $actor, int $senderId, array $entityIds): IntakeSender
    {
        $bound = $this->actingClassificationId($actor, lifecycle: false, entities: true);
        $entityIds = array_values(array_unique(array_map('intval', $entityIds)));

        return DB::transaction(function () use ($actor, $senderId, $entityIds, $bound): IntakeSender {
            $currentBound = $this->actingClassificationId($actor, lifecycle: false, entities: true);
            if ($currentBound !== $bound) {
                throw new InvalidArgumentException('permission_denied');
            }
            $sender = IntakeSender::query()->lockForUpdate()->find($senderId);
            if ($sender === null || ($bound !== null && (int) $sender->classification_id !== $bound)) {
                throw new InvalidArgumentException('sender_not_found');
            }
            $this->refuseOwnIdentity($actor, $sender->user_id);
            if ($sender->user_id === null) {
                throw new InvalidArgumentException('sender_not_linked');
            }
            if ($entityIds === [] && $sender->is_active) {
                throw new InvalidArgumentException('active_sender_requires_entity');
            }

            $user = User::query()->lockForUpdate()->findOrFail($sender->user_id);
            $before = UserScopeGrant::query()
                ->where('user_id', $user->id)
                ->whereNotNull('entity_id')
                ->pluck('entity_id')
                ->map(fn ($id): int => (int) $id)
                ->all();

            if ($entityIds === []) {
                UserScopeGrant::query()
                    ->where('user_id', $user->id)
                    ->whereNotNull('entity_id')
                    ->delete();
                $sender->forceFill(['entity_id' => null])->save();
                $this->scopes->forget($user);
                $this->audit->success(self::MODULE, 'sender.entities.synced', $actor, [
                    'intake_sender_id' => $sender->id,
                    'target_user_id' => $user->id,
                    'previous_entity_ids' => $before,
                    'entity_ids' => [],
                ]);

                return $sender->fresh();
            }

            $set = $this->entityAssignments->validate(
                $entityIds,
                $bound,
                $sender->classification_id,
                true,
            );

            $this->syncGrants($user, $set, $actor->id);

            $primary = $this->entityAssignments->primaryEntity($set, $sender->entity_id);
            $sender->forceFill([
                'entity_id' => $primary->id,
                'classification_id' => $set['classification']->id,
            ])->save();
            $this->scopes->forget($user);

            $this->audit->success(self::MODULE, 'sender.entities.synced', $actor, [
                'intake_sender_id' => $sender->id,
                'target_user_id' => $user->id,
                'previous_entity_ids' => $before,
                'entity_ids' => $set['entity_ids'],
            ]);

            return $sender->fresh();
        }, 3);
    }

    /**
     * Take one Entity away, leaving the rest.
     *
     * Effective immediately: `RequestDestinationService` reads the grants on
     * every message, so a sender part-way through a conversation is refused at
     * the next step rather than at the next deploy.
     *
     * Removing the Entity the compatibility row names repoints that row at
     * another one the sender still holds — the readiness verifier requires it
     * to name one of them, and leaving it pointing at a revoked branch would
     * report the sender as misconfigured for something an administrator did
     * deliberately.
     *
     * @throws InvalidArgumentException
     */
    public function removeEntityAssignment(User $actor, int $senderId, int $entityId): IntakeSender
    {
        $bound = $this->actingClassificationId($actor, lifecycle: false, entities: true);

        return DB::transaction(function () use ($actor, $senderId, $entityId, $bound): IntakeSender {
            $sender = IntakeSender::query()->lockForUpdate()->find($senderId);
            if ($sender === null || ($bound !== null && (int) $sender->classification_id !== $bound)) {
                throw new InvalidArgumentException('sender_not_found');
            }
            $this->refuseOwnIdentity($actor, $sender->user_id);
            if ($sender->user_id === null) {
                throw new InvalidArgumentException('sender_not_linked');
            }

            $user = User::query()->lockForUpdate()->findOrFail($sender->user_id);

            $targetGrant = UserScopeGrant::query()
                ->where('user_id', $user->getKey())
                ->where('scope_key', 'e:'.$entityId)
                ->lockForUpdate()
                ->first();
            if ($targetGrant === null) {
                throw new InvalidArgumentException('assignment_not_found');
            }

            $grantCount = UserScopeGrant::query()
                ->where('user_id', $user->getKey())
                ->whereNotNull('entity_id')
                ->lockForUpdate()
                ->count();
            if ($sender->is_active && $grantCount <= 1) {
                throw new InvalidArgumentException('active_sender_requires_entity');
            }

            $targetGrant->delete();

            if ((int) $sender->entity_id === $entityId) {
                $remaining = UserScopeGrant::query()
                    ->where('user_id', $user->getKey())
                    ->whereNotNull('entity_id')
                    ->orderBy('id')
                    ->value('entity_id');

                $sender->forceFill(['entity_id' => $remaining])->save();
            }

            $this->scopes->forget($user);

            $this->audit->success(self::MODULE, 'sender.entity.removed', $actor, [
                'intake_sender_id' => $sender->getKey(),
                'target_user_id' => $user->getKey(),
                'entity_id' => $entityId,
            ]);

            return $sender->fresh();
        }, 3);
    }

    public function assignEntity(User $actor, int $senderId, int $entityId): IntakeSender
    {
        $bound = $this->actingClassificationId($actor, lifecycle: false, entities: true);

        return DB::transaction(function () use ($actor, $senderId, $entityId, $bound): IntakeSender {
            $sender = IntakeSender::query()->lockForUpdate()->find($senderId);
            if ($sender === null || ($bound !== null && (int) $sender->classification_id !== $bound)) {
                throw new InvalidArgumentException('sender_not_found');
            }
            $this->refuseOwnIdentity($actor, $sender->user_id);

            $set = $this->entityAssignments->validate(
                [$entityId],
                $bound,
                $sender->classification_id,
                true,
            );
            $entity = $this->entityAssignments->primaryEntity($set);
            $classification = $set['classification'];

            $previousEntityId = $sender->entity_id;
            $sender->forceFill([
                'entity_id' => $entity->id,
                'classification_id' => $classification->id,
            ])->save();

            // Only a linked sender has an assignment to move. An unlinked
            // compatibility row still records its entity, so the later link
            // finds it already decided.
            if ($sender->user_id !== null) {
                $user = User::query()->lockForUpdate()->find($sender->user_id);
                if ($user !== null) {
                    $this->replaceAssignment($user, $set);
                }
            }

            $this->audit->success(
                self::MODULE,
                $previousEntityId === null ? 'sender.entity.assigned' : 'sender.entity.changed',
                $actor,
                [
                    'intake_sender_id' => $sender->id,
                    'target_user_id' => $sender->user_id,
                    'classification_id' => $classification->id,
                    'previous_entity_id' => $previousEntityId,
                    'entity_id' => $entity->id,
                ],
            );

            return $sender->fresh();
        }, 3);
    }

    // ---- linking an existing user ---------------------------------------------

    /**
     * Adopt an existing platform user into an existing compatibility record.
     *
     * Every conflict is a refusal, never a repair: a wrong role, an existing
     * link on either side, or a chat id that disagrees all stop here and ask a
     * human to resolve them explicitly. Silently changing somebody's role to
     * make a link succeed is exactly the escalation this phase must not have.
     */
    public function linkExistingUser(User $actor, int $senderId, int $userId): IntakeSender
    {
        $bound = $this->actingClassificationId($actor);
        $this->refuseOwnIdentity($actor, $userId);

        return DB::transaction(function () use ($actor, $senderId, $userId, $bound): IntakeSender {
            $sender = IntakeSender::query()->lockForUpdate()->find($senderId);
            if ($sender === null || ($bound !== null && (int) $sender->classification_id !== $bound)) {
                throw new InvalidArgumentException('sender_not_found');
            }
            if ($sender->user_id !== null) {
                throw new InvalidArgumentException('sender_already_linked');
            }

            $user = User::query()->lockForUpdate()->find($userId);
            if ($user === null || $user->isDisabled()) {
                throw new InvalidArgumentException('user_not_found');
            }
            if ($user->role !== self::ROLE) {
                throw new InvalidArgumentException('role_conflict');
            }
            if (IntakeSender::query()->where('user_id', $user->id)->exists()) {
                throw new InvalidArgumentException('user_already_linked');
            }
            // The chat id is the evidence. An existing allow-list row always
            // carries one, and the user must hold the same one — that exact
            // match is the whole basis for saying these two are the same
            // person. A missing or different id is a conflict for a human to
            // resolve, not something to assume past.
            if ($sender->telegram_id !== $user->telegram_chat_id) {
                throw new InvalidArgumentException('telegram_conflict');
            }

            $sender->forceFill(['user_id' => $user->id])->save();
            // The branch is the record's own — chosen earlier by whoever held
            // `senders.entities.manage` — so linking completes it rather than
            // choosing one, and needs only the lifecycle key.
            if ($sender->entity_id !== null) {
                $set = $this->entityAssignments->validate(
                    [(int) $sender->entity_id],
                    $bound,
                    $sender->classification_id,
                    true,
                );
                $this->replaceAssignment($user, $set);
            }

            $this->audit->success(self::MODULE, 'sender.user.linked', $actor, [
                'intake_sender_id' => $sender->id,
                'target_user_id' => $user->id,
                'classification_id' => $sender->classification_id,
                'entity_id' => $sender->entity_id,
            ]);

            return $sender->fresh();
        }, 3);
    }

    // ---- telegram ---------------------------------------------------------------

    /**
     * Bind a chat to a linked sender, on both sides at once.
     *
     * `TelegramLinkService` stays the only writer of `users.telegram_chat_id`
     * and keeps its uniqueness and its audit trail; this adds the allow-list
     * row's copy so the bot recognises the same chat. The two are written in one
     * transaction because a user linked to a chat the bot will not answer, or an
     * allow-list entry pointing at nobody, are both worse than neither.
     *
     * The row is written first, then the user: `TelegramLinkService` moves
     * every other Intake row of this person to the same chat in the same
     * transaction (`IntakeIdentityLinkGuard::followUserChat()`), so all of
     * them, and the user, end on one chat.
     */
    public function linkTelegram(User $actor, int $senderId, string $rawChatId): IntakeSender
    {
        $bound = $this->actingClassificationId($actor, telegram: true);

        return DB::transaction(function () use ($actor, $senderId, $rawChatId, $bound): IntakeSender {
            $sender = IntakeSender::query()->lockForUpdate()->find($senderId);
            if ($sender === null || ($bound !== null && (int) $sender->classification_id !== $bound)) {
                throw new InvalidArgumentException('sender_not_found');
            }
            if ($sender->user_id === null) {
                // Without a platform user there is nothing to bind the chat to.
                throw new InvalidArgumentException('sender_not_linked');
            }

            $chatId = $this->telegramLinks->normalize($rawChatId);
            $conflicting = IntakeSender::query()
                ->where('telegram_id', $chatId)->whereKeyNot($sender->id)->exists();
            if ($conflicting) {
                throw new InvalidArgumentException(TelegramLinkService::ERR_DUPLICATE);
            }

            $user = User::query()->lockForUpdate()->findOrFail($sender->user_id);
            $sender->forceFill(['telegram_id' => $chatId])->save();
            $this->telegramLinks->link($actor, $user, $chatId);

            $this->audit->success(self::MODULE, 'sender.telegram.linked', $actor, [
                'intake_sender_id' => $sender->id,
                'target_user_id' => $user->id,
                'classification_id' => $sender->classification_id,
            ]);

            return $sender->fresh();
        }, 3);
    }

    /**
     * Detach the chat, leaving the identity and the assignment intact.
     *
     * The allow-list row keeps its primary key and its submissions; it just
     * stops answering to a chat, which is what revoking bot access means. The
     * reserved placeholder stands in because the bot's key cannot be null.
     */
    public function unlinkTelegram(User $actor, int $senderId): IntakeSender
    {
        $bound = $this->actingClassificationId($actor, telegram: true);

        return DB::transaction(function () use ($actor, $senderId, $bound): IntakeSender {
            $sender = IntakeSender::query()->lockForUpdate()->find($senderId);
            if ($sender === null || ($bound !== null && (int) $sender->classification_id !== $bound)) {
                throw new InvalidArgumentException('sender_not_found');
            }
            if ($sender->user_id === null) {
                throw new InvalidArgumentException('sender_not_linked');
            }

            $user = User::query()->lockForUpdate()->findOrFail($sender->user_id);
            // The row first, for the reason given on linkTelegram().
            $sender->forceFill(['telegram_id' => 'pending:'.$user->id])->save();
            $this->telegramLinks->unlink($actor, $user);

            $this->audit->success(self::MODULE, 'sender.telegram.unlinked', $actor, [
                'intake_sender_id' => $sender->id,
                'target_user_id' => $user->id,
                'classification_id' => $sender->classification_id,
            ]);

            return $sender->fresh();
        }, 3);
    }

    // ---- lifecycle --------------------------------------------------------------

    /**
     * Disable a sender while preserving its profile and history.
     *
     * The row carries the Telegram allow-list entry and is referenced by the
     * submissions this person filed; removing it would erase that history. The
     * platform user, if any, is disabled through the same act so a disabled
     * sender cannot keep operating on the web either.
     *
     * Enabling is refused while its user no longer matches the row — a role
     * changed away from Sender, or a chat changed on the Users page while the
     * row was inactive. An inactive row constrains nothing, which is what
     * makes those generic changes legal; reactivating is where the two sides
     * have to agree again.
     */
    public function setActive(User $actor, int $senderId, bool $active): IntakeSender
    {
        $bound = $this->actingClassificationId($actor);

        return DB::transaction(function () use ($actor, $senderId, $active, $bound): IntakeSender {
            $sender = IntakeSender::query()->lockForUpdate()->find($senderId);
            if ($sender === null || ($bound !== null && (int) $sender->classification_id !== $bound)) {
                throw new InvalidArgumentException('sender_not_found');
            }

            $user = $sender->user_id === null ? null : User::query()->lockForUpdate()->find($sender->user_id);
            $conflict = $active && ! $sender->is_active && $user !== null
                ? $this->intakeIdentities->activationConflict(IntakeIdentityLinkGuard::SENDER, $sender->telegram_id, $user)
                : null;
            if ($conflict !== null) {
                throw new InvalidArgumentException($conflict);
            }

            $sender->forceFill(['is_active' => $active])->save();

            if ($sender->user_id !== null) {
                // Only ever the disabled_at flag, and only for this sender's own
                // user. No password, no TOTP, no recovery code, no other role.
                $user?->forceFill(['disabled_at' => $active ? null : now()])->save();
            }

            $this->audit->success(self::MODULE, $active ? 'sender.reactivated' : 'sender.disabled', $actor, [
                'intake_sender_id' => $sender->id,
                'target_user_id' => $sender->user_id,
                'classification_id' => $sender->classification_id,
            ]);

            return $sender->fresh();
        }, 3);
    }

    /** @return array<string,mixed> */
    public function deletionImpact(User $actor, int $senderId): array
    {
        $bound = $this->actingClassificationId($actor);
        $sender = IntakeSender::query()->with('user')->find($senderId);
        if ($sender === null || ($bound !== null && (int) $sender->classification_id !== $bound)) {
            throw new InvalidArgumentException('sender_not_found');
        }

        $userId = $sender->user_id === null ? null : (int) $sender->user_id;
        $requestCount = IntakeSubmission::withTrashed()->where(function ($query) use ($sender, $userId): void {
            $query->where('sender_telegram_id', $sender->telegram_id);
            if ($userId !== null) {
                $query->orWhere('created_by_user_id', $userId);
            }
        })->count();
        $mailActivity = $userId === null ? 0 : CodeRequestLog::query()->where('user_id', $userId)->count();
        $blockers = array_values(array_filter([
            $requestCount > 0 ? ['type' => 'submissions', 'count' => $requestCount] : null,
            $mailActivity > 0 ? ['type' => 'code_requests', 'count' => $mailActivity] : null,
        ]));

        $dedicatedUser = $sender->user !== null
            && $sender->user->role === self::ROLE
            && ! $sender->user->is_admin
            && ! IntakeOperator::query()->where('user_id', $sender->user->id)->exists()
            && ! IntakePartySupervisor::query()->where('user_id', $sender->user->id)->exists();

        return [
            'person' => ['id' => $sender->id, 'name' => $sender->user?->name ?? $sender->label, 'email' => $sender->user?->email],
            'can_hard_delete' => $blockers === [],
            'blockers' => $blockers,
            'removes' => array_values(array_filter([
                'sender_profile',
                'entity_grants',
                $dedicatedUser ? 'telegram_link' : null,
                $dedicatedUser ? 'explicit_permissions' : null,
                $dedicatedUser ? 'dedicated_platform_user' : null,
            ])),
            'dedicated_user' => $dedicatedUser,
        ];
    }

    public function hardDelete(User $actor, int $senderId): void
    {
        $this->actingClassificationId($actor);

        $blockers = DB::transaction(function () use ($actor, $senderId): ?array {
            $sender = IntakeSender::query()->lockForUpdate()->find($senderId);
            if ($sender === null) {
                throw new InvalidArgumentException('sender_not_found');
            }
            $impact = $this->deletionImpact($actor, $senderId);
            if (! $impact['can_hard_delete']) {
                return $impact['blockers'];
            }

            $user = $sender->user_id === null ? null : User::query()->lockForUpdate()->find($sender->user_id);
            $dedicatedUser = (bool) ($impact['dedicated_user'] ?? false);
            if ($user !== null) {
                UserScopeGrant::query()->where('user_id', $user->id)->whereNotNull('entity_id')->delete();
            }
            if ($user !== null && $dedicatedUser) {
                TelegramUser::query()->where('user_id', $user->id)->delete();
                PlatformUserPermission::query()->where('user_id', $user->id)->delete();
                $user->tokens()->delete();
            }
            $sender->forceFill(['user_id' => null])->save();

            $sender->deleteUnreferenced();
            if ($user !== null && $dedicatedUser) {
                $user->delete();
            }

            $this->audit->success(self::MODULE, 'sender.deleted', $actor, [
                'intake_sender_id' => $senderId,
                'target_user_id' => $user?->id,
            ]);

            return null;
        }, 3);

        if ($blockers !== null) {
            $this->audit->denied(self::MODULE, 'sender.delete_blocked', $actor, [
                'intake_sender_id' => $senderId,
                'blockers' => $blockers,
            ]);
            throw new InvalidArgumentException('sender_delete_blocked');
        }
    }

    // ---- internals ---------------------------------------------------------------

    /**
     * Replace a user's entity assignment with the validated primary Entity.
     *
     * Deletes only this user's own grants and writes one. The delete is scoped
     * to the user, so an unrelated person's grant is never touched, and doing
     * both inside the caller's transaction is what stops a concurrent
     * reassignment leaving two valid entity assignments behind.
     *
     * @param  array{classification:Classification,entities:Collection<int,Entity>,entity_ids:list<int>}  $set
     */
    private function replaceAssignment(User $user, array $set): void
    {
        UserScopeGrant::query()->where('user_id', $user->id)->delete();
        $entity = $this->entityAssignments->primaryEntity($set);
        (new UserScopeGrant)->forceFill([
            'user_id' => $user->id,
            'entity_id' => $entity->id,
            'granted_at' => now(),
        ])->save();

        $this->scopes->forget($user);
    }

    /**
     * @param  array{classification:Classification,entities:Collection<int,Entity>,entity_ids:list<int>}  $set
     */
    private function syncGrants(User $user, array $set, ?int $actorId): void
    {
        UserScopeGrant::query()->where('user_id', $user->id)->whereNotNull('entity_id')->delete();
        foreach ($set['entity_ids'] as $entityId) {
            UserScopeGrant::query()->create([
                'user_id' => $user->id,
                'scope_key' => 'e:'.$entityId,
                'entity_id' => $entityId,
                'granted_at' => now(),
                'granted_by_user_id' => $actorId,
            ]);
        }
    }

    /** Create or adopt the compatibility row this user files through. */
    private function upsertCompatibilityRow(
        User $user,
        Entity $entity,
        Classification $classification,
        IntakeIdentityProvisioning $provisioning,
    ): IntakeSender {
        return $this->compatibilityRow(
            $user,
            $entity,
            $classification,
            $provisioning->intake_sender_id,
            $provisioning->telegram_chat_id,
            $provisioning->created_by_user_id,
        );
    }

    /**
     * The same row, without an invitation behind it.
     *
     * Adding an existing user has no `IntakeIdentityProvisioning` — there is no
     * invitation and nothing to complete — but it needs exactly this adoption
     * order. Split rather than copied: two versions of "which allow-list row is
     * this person's" is how one human ends up with two.
     */
    private function compatibilityRow(
        User $user,
        Entity $entity,
        Classification $classification,
        ?int $senderIdHint,
        ?string $telegramChatId,
        ?int $createdByUserId,
    ): IntakeSender {
        $sender = $senderIdHint !== null
            ? IntakeSender::query()->lockForUpdate()->find($senderIdHint)
            : null;

        // A chat id already on the allow-list belongs to an existing record;
        // adopt it rather than create a second row for the same chat, which the
        // unique index would refuse anyway.
        if ($sender === null && $telegramChatId !== null) {
            $sender = IntakeSender::query()->lockForUpdate()
                ->where('telegram_id', $telegramChatId)->first();
        }

        /*
         * And the row this person already has, whether or not the invitation
         * knew about it.
         *
         * `intake_senders_user_unique` allows exactly one row per user, so a
         * second invitation for somebody who is already a sender — to widen
         * their entities, or to reissue a password — has to adopt that row.
         * Without this lookup it built a new one and the unique index refused
         * it as a QueryException, which is not one of this flow's named
         * refusals: acceptance died with the generic `provisioning_failed`,
         * nothing was written, and the operator was told only to try the same
         * link again, which failed the same way every time.
         */
        if ($sender === null) {
            $sender = IntakeSender::query()->lockForUpdate()
                ->where('user_id', $user->id)->first();
        }

        if ($sender !== null && $sender->user_id !== null && (int) $sender->user_id !== $user->id) {
            throw new InvalidArgumentException('sender_already_linked');
        }

        $sender ??= new IntakeSender;
        $sender->forceFill([
            'user_id' => $user->id,
            'entity_id' => $entity->id,
            'classification_id' => $classification->id,
            'label' => $sender->label ?? $user->name,
            'is_active' => true,
            'added_by_user_id' => $sender->added_by_user_id ?? $createdByUserId,
        ]);

        /*
         * The person's chat, never the row's old one: an adopted row kept the
         * chat it was typed with while its user held another, and that old
         * phone went on answering as the Sender. The invitation's chat stands
         * in until acceptance links it to the user, which moves every row of
         * theirs onto it; the reserved placeholder (the bot's own unique key
         * cannot be null) until a chat is bound.
         */
        $sender->forceFill([
            'telegram_id' => $user->telegram_chat_id ?? $telegramChatId ?? 'pending:'.$user->id,
        ]);

        $sender->save();

        return $sender;
    }

    /**
     * Who this address may be invited for, and whose pending intent it may
     * overwrite.
     *
     * This used to allow the invitation through whenever the roles matched,
     * reading that as "a resend". Two different people who are both senders
     * match, which is how one account came to hold two people s data: see
     * `InviteCollisionGuard`.
     *
     * @param  list<int>  $entityIds  the branch this invitation would land in
     */
    private function assertEmailIsInvitable(
        string $email,
        int $classificationId,
        array $entityIds,
        bool $replacePending,
    ): void {
        $this->collisions->assertInvitable($email, self::ROLE);

        $this->collisions->assertPendingInviteReplaceable($email, [
            'role' => self::ROLE,
        ], $replacePending);

        if ($replacePending) {
            return;
        }

        /*
         * And the branch, which lives on the provisioning row rather than the
         * invitation, so the platform guard cannot see it.
         *
         * Without this, re-inviting the same address to a DIFFERENT entity
         * silently rewrote where the first invitee was going to land — the
         * provisioning row is deleted and recreated a few lines below, and the
         * original link then delivered somebody into a branch nobody chose for
         * them.
         */
        $pending = $this->collisions->usablePendingInvite($email);
        if ($pending === null) {
            return;
        }

        $existing = IntakeIdentityProvisioning::query()
            ->where('user_invite_id', $pending->id)->first();
        if ($existing === null || $existing->isCompleted()) {
            return;
        }

        $current = array_values(array_unique(array_map(
            'intval',
            $existing->entity_ids ?: [$existing->entity_id],
        )));
        sort($current, SORT_NUMERIC);

        if ((int) $existing->classification_id !== $classificationId || $current !== $entityIds) {
            throw new InvalidArgumentException(InviteCollisionGuard::ERR_PENDING);
        }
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

    /** An existing allow-list row for this chat, so acceptance adopts it. */
    private function adoptableSenderId(?string $chatId): ?int
    {
        if ($chatId === null) {
            return null;
        }

        $sender = IntakeSender::query()->where('telegram_id', $chatId)->first();
        if ($sender === null) {
            return null;
        }
        if ($sender->user_id !== null) {
            throw new InvalidArgumentException('sender_already_linked');
        }

        return $sender->id;
    }

    private function ttl(?int $hours): int
    {
        return max(1, min(720, $hours ?? 168));
    }
}
