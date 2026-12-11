<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\StarlinkIntake\Models\IntakeGroup;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakePartySupervisor;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Modules\StarlinkIntake\Services\Claim\RequestOwnershipReleaseService;
use App\Modules\StarlinkIntake\Services\Identity\SupervisorIdentityService;
use App\Modules\StarlinkIntake\Services\OperatorClassificationAssignmentService;
use App\Platform\Audit\AuditLogger;
use App\Platform\Auth\Services\IntakeIdentityLinkGuard;
use App\Platform\Auth\Services\PlatformPermissionService;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The Telegram intake configuration a classification owns: its group, senders,
 * supervisors and internal operators.
 *
 * This is the only writer for those relations. The retired intake-party
 * controllers delegate here, so there is one set of rules, one authorisation
 * check and one audit trail regardless of which endpoint a client calls.
 *
 * Every method writes `classification_id`. Nothing here treats the intake party
 * as an owner.
 */
final readonly class ClassificationIntakeConfigService
{
    public function __construct(
        private PlatformPermissionService $permissions,
        private AuditLogger $audit,
        // The canonical supervisor provisioning, reused rather than
        // reimplemented: "Add Supervisor" has to grant the same authority the
        // invitation flow does, or it reports success and does half the job.
        private SupervisorIdentityService $supervisorIdentities,
        private IntakeIdentityLinkGuard $intakeIdentities,
        private OperatorClassificationAssignmentService $operatorAssignments,
        private RequestOwnershipReleaseService $releases,
    ) {}

    /**
     * Points a classification at the Telegram group its requests route to.
     * `null` detaches it.
     */
    public function setGroup(User $actor, Classification $classification, ?int $groupId): Classification
    {
        $this->authorize($actor, 'group');

        if ($groupId !== null && ! IntakeGroup::query()->whereKey($groupId)->exists()) {
            throw new InvalidArgumentException('intake_group_not_found');
        }

        $previous = $classification->intake_group_id;
        $classification->forceFill(['intake_group_id' => $groupId])->save();

        $this->audit->success('accounts', 'classification.intake_group.changed', $actor, [
            'classification_id' => $classification->id,
            'previous_group_id' => $previous,
            'group_id' => $groupId,
        ]);

        return $classification->refresh();
    }

    /** Moves an existing allow-listed sender to this classification. */
    public function attachSender(User $actor, Classification $classification, int $senderId): IntakeSender
    {
        $this->authorize($actor, 'senders');

        $sender = IntakeSender::query()->find($senderId);
        if ($sender === null) {
            throw new InvalidArgumentException('intake_sender_not_found');
        }

        $sender->forceFill(['classification_id' => $classification->id])->save();

        $this->audit->success('accounts', 'classification.sender.attached', $actor, [
            'classification_id' => $classification->id,
            'sender_id' => $sender->id,
        ]);

        return $sender->refresh();
    }

    /**
     * Detaches a sender. It keeps existing but files nowhere until reassigned —
     * deleting it would destroy the allow-list entry and its history.
     */
    public function detachSender(User $actor, Classification $classification, int $senderId): void
    {
        $this->authorize($actor, 'senders');

        $sender = IntakeSender::query()
            ->where('classification_id', $classification->id)
            ->whereKey($senderId)->first();
        if ($sender === null) {
            throw new InvalidArgumentException('intake_sender_not_found');
        }

        $sender->forceFill(['classification_id' => null])->save();

        $this->audit->success('accounts', 'classification.sender.detached', $actor, [
            'classification_id' => $classification->id,
            'sender_id' => $senderId,
        ]);
    }

    /** @param array{name:string,telegram_id:string} $data */
    public function addSupervisor(User $actor, Classification $classification, array $data): IntakePartySupervisor
    {
        $this->authorize($actor, 'supervisors');

        $identity = $this->supervisorIdentityFrom($data);

        // Nobody makes themselves a Supervisor: the record carries approval
        // authority over this whole Classification, and choosing your own is
        // what `SupervisorIdentityService` refuses on its own page too. An
        // administrator is never a Supervisor's user, so no exception is needed.
        if ($identity['user_id'] !== null && (int) $identity['user_id'] === (int) $actor->getKey()) {
            $this->audit->denied('accounts', 'classification.supervisor.add_refused', $actor, [
                'classification_id' => $classification->id,
                'reason' => 'cannot_self',
            ]);
            throw new InvalidArgumentException('cannot_self');
        }

        $duplicate = IntakePartySupervisor::query()
            ->where('classification_id', $classification->id)
            ->where('telegram_id', $identity['telegram_id'])
            ->exists();
        if ($duplicate) {
            throw new InvalidArgumentException('supervisor_already_exists');
        }

        /*
         * The record and the authority land together, or neither does.
         *
         * A record without a grant is somebody the page reported as a
         * supervisor who is refused by every decision they open; a grant
         * without a record is scope nobody asked for. Both halves are what
         * `SupervisorApprovalController` resolves before it will let anyone
         * approve, so both are written in one transaction.
         */
        $supervisor = DB::transaction(function () use ($classification, $identity, $actor): IntakePartySupervisor {
            $supervisor = new IntakePartySupervisor;
            $supervisor->forceFill([
                'classification_id' => $classification->id,
                // Written for the compatibility window only; the column is
                // dropped in the contract release. Nullable, so may be null.
                'intake_party_id' => $this->legacyPartyId($classification),
                'user_id' => $identity['user_id'],
                'name' => $identity['name'],
                'telegram_id' => $identity['telegram_id'],
                'is_active' => true,
                'added_by_user_id' => $actor->id,
            ])->save();

            if ($identity['user'] !== null) {
                // Throws on an inactive classification or a role that changed
                // under us, and the transaction takes the record with it.
                $this->supervisorIdentities->provisionClassificationScope(
                    $identity['user'], (int) $classification->id,
                );
            }

            return $supervisor;
        }, 3);

        $this->audit->success('accounts', 'classification.supervisor.added', $actor, [
            'classification_id' => $classification->id,
            'supervisor_id' => $supervisor->id,
            'target_user_id' => $identity['user_id'],
            'scope_provisioned' => $identity['user'] !== null,
        ]);

        return $supervisor->refresh();
    }

    /** @param array<string,mixed> $data */
    public function updateSupervisor(User $actor, Classification $classification, int $supervisorId, array $data): IntakePartySupervisor
    {
        $this->authorize($actor, 'supervisors');

        $supervisor = $this->findSupervisor($classification, $supervisorId);

        /*
         * A linked record's identity belongs to its user, and stays there.
         *
         * `name` and `telegram_id` are copies taken from the platform account
         * when the supervisor was added. Editing either one independently is
         * precisely the two-identities-for-one-person drift that selecting a
         * user removed: a chat id that no longer matches the account makes a
         * supervisor the bot cannot match and the web cannot attribute, and
         * nothing stored afterwards says which of the two was meant.
         *
         * Renaming the person, or moving their chat, is done on the user —
         * `SupervisorIdentityService::linkTelegram` writes both sides at once.
         *
         * Legacy rows with no `user_id` keep the manual editor: their typed
         * pair is the only identity they have, and creating a fresh record to
         * correct a typo would detach every approval the old one is named in.
         */
        $identityFields = array_intersect_key($data, array_flip(['name', 'telegram_id']));
        if ($supervisor->user_id !== null && $identityFields !== []) {
            throw new InvalidArgumentException('supervisor_identity_is_user_backed');
        }
        /*
         * A compatibility row's typed chat may not become a person's: a chat a
         * Platform User holds, or another identity answers to, would be a
         * second identity for one phone. That person's row is linked on the
         * Supervisor page instead.
         */
        if (isset($data['telegram_id']) && (string) $data['telegram_id'] !== (string) $supervisor->telegram_id
            && $this->chatIsTaken((string) $data['telegram_id'], $supervisor)) {
            throw new InvalidArgumentException('intake_chat_in_use');
        }
        if (($data['is_active'] ?? null) === true) {
            $this->assertMayReactivate($supervisor);
        }

        $supervisor->forceFill(array_intersect_key($data, array_flip(['name', 'telegram_id', 'is_active'])))->save();

        $this->audit->success('accounts', 'classification.supervisor.updated', $actor, [
            'classification_id' => $classification->id,
            'supervisor_id' => $supervisor->id,
        ]);

        return $supervisor->refresh();
    }

    /**
     * Takes a supervisor off the rota. There is no delete.
     *
     * The row's primary key is the only record of who approved or rejected
     * each activation request, so removing it would rewrite history rather than
     * tidy it. Everything is kept — key, platform user, Telegram identity,
     * classification, approval references — and only `is_active` changes.
     * Approval eligibility is already gated on that flag, so a deactivated
     * supervisor stops being able to act the moment this returns.
     */
    public function disableSupervisor(User $actor, Classification $classification, int $supervisorId): IntakePartySupervisor
    {
        $this->authorize($actor, 'supervisors');

        $supervisor = $this->findSupervisor($classification, $supervisorId);
        $supervisor->forceFill(['is_active' => false])->save();

        $this->audit->success('accounts', 'classification.supervisor.disabled', $actor, [
            'classification_id' => $classification->id,
            'supervisor_id' => $supervisor->id,
        ]);

        return $supervisor->refresh();
    }

    /**
     * Moves a supervisor to this classification.
     *
     * Used by the deprecated party endpoint when a caller changes `party_id`.
     * Refuses a move that would duplicate a Telegram id already supervising the
     * target, which the unique index would reject anyway.
     */
    public function moveSupervisor(User $actor, Classification $classification, int $supervisorId): IntakePartySupervisor
    {
        $this->authorize($actor, 'supervisors');

        $supervisor = IntakePartySupervisor::query()->find($supervisorId);
        if ($supervisor === null) {
            throw new InvalidArgumentException('supervisor_not_found');
        }

        $duplicate = IntakePartySupervisor::query()
            ->where('classification_id', $classification->id)
            ->where('telegram_id', $supervisor->telegram_id)
            ->whereKeyNot($supervisorId)
            ->exists();
        if ($duplicate) {
            throw new InvalidArgumentException('supervisor_already_exists');
        }

        $previous = $supervisor->classification_id;
        $supervisor->forceFill([
            'classification_id' => $classification->id,
            'intake_party_id' => $this->legacyPartyId($classification),
        ])->save();

        $this->audit->success('accounts', 'classification.supervisor.moved', $actor, [
            'classification_id' => $classification->id,
            'previous_classification_id' => $previous,
            'supervisor_id' => $supervisorId,
        ]);

        return $supervisor->refresh();
    }

    /**
     * Puts a deactivated supervisor back on the rota.
     *
     * The counterpart to disableSupervisor, and the reason deactivation is an
     * acceptable substitute for deletion: taking somebody off the rota has to
     * be undoable, or people reach for delete instead.
     *
     * The row keeps everything — its primary key, its platform user, its
     * Telegram identity, its classification and every approval that names it —
     * so reactivating restores operational eligibility and nothing else.
     */
    public function reactivateSupervisor(User $actor, Classification $classification, int $supervisorId): IntakePartySupervisor
    {
        $this->authorize($actor, 'supervisors');

        $supervisor = $this->findSupervisor($classification, $supervisorId);
        $this->assertMayReactivate($supervisor);
        $supervisor->forceFill(['is_active' => true])->save();

        $this->audit->success('accounts', 'classification.supervisor.reactivated', $actor, [
            'classification_id' => $classification->id,
            'supervisor_id' => $supervisor->id,
        ]);

        return $supervisor->refresh();
    }

    /**
     * A linked record goes back on the rota only beside a user who still
     * matches it — see `IntakeIdentityLinkGuard::activationConflict()`. An
     * unlinked legacy record has no user to disagree with.
     */
    private function assertMayReactivate(IntakePartySupervisor $supervisor): void
    {
        if ($supervisor->is_active || $supervisor->user_id === null) {
            return;
        }

        $user = User::query()->find($supervisor->user_id);
        $conflict = $user === null
            ? null
            : $this->intakeIdentities->activationConflict(IntakeIdentityLinkGuard::SUPERVISOR, $supervisor->telegram_id, $user);
        if ($conflict !== null) {
            throw new InvalidArgumentException($conflict);
        }
    }

    public function attachOperator(User $actor, Classification $classification, int $operatorId): void
    {
        $this->authorize($actor, 'operators');

        $operator = IntakeOperator::query()->find($operatorId);
        if ($operator === null) {
            throw new InvalidArgumentException('intake_operator_not_found');
        }
        // The same self-guard as the operators page — one rule, one method.
        $this->operatorAssignments->refuseOwnOperator($actor, $operator, 'classification_page');

        // insertOrIgnore against the (operator, classification) unique index, so
        // attaching twice is a no-op rather than a duplicate assignment.
        DB::table('intake_operator_party')->insertOrIgnore([
            'intake_operator_id' => $operatorId,
            'classification_id' => $classification->id,
            'intake_party_id' => $this->legacyPartyId($classification),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->audit->success('accounts', 'classification.operator.attached', $actor, [
            'classification_id' => $classification->id,
            'operator_id' => $operatorId,
        ]);
    }

    public function detachOperator(User $actor, Classification $classification, int $operatorId): void
    {
        $this->authorize($actor, 'operators');

        $operator = IntakeOperator::query()->find($operatorId);
        if ($operator !== null) {
            $this->operatorAssignments->refuseOwnOperator($actor, $operator, 'classification_page');
        }

        DB::table('intake_operator_party')
            ->where('classification_id', $classification->id)
            ->where('intake_operator_id', $operatorId)
            ->delete();

        $this->audit->success('accounts', 'classification.operator.detached', $actor, [
            'classification_id' => $classification->id,
            'operator_id' => $operatorId,
        ]);

        // Their pending requests here are no longer theirs (2026-10-22).
        if ($operator !== null) {
            $this->releases->release($operator, [(int) $classification->id], RequestOwnershipReleaseService::REASON_ASSIGNMENT_REVOKED, $actor);
        }
    }

    /**
     * The whole intake configuration for one classification, for display.
     *
     * @return array<string,mixed>
     */
    public function configFor(Classification $classification): array
    {
        $group = $classification->intake_group_id === null
            ? null
            : IntakeGroup::query()->find($classification->intake_group_id);

        return [
            'group' => $group === null ? null : [
                'id' => $group->id,
                'name' => $group->name,
                // The chat id is operational configuration an administrator must
                // see to verify routing; it is not a secret.
                'telegram_chat_id' => $group->telegram_chat_id,
                'thread_new_activation' => $group->thread_new_activation,
                'thread_fault' => $group->thread_fault,
                'thread_password_change' => $group->thread_password_change,
                'thread_violations' => $group->thread_violations,
                'is_active' => (bool) $group->is_active,
            ],
            'senders' => IntakeSender::query()
                ->where('classification_id', $classification->id)
                ->orderBy('label')
                ->get(['id', 'telegram_id', 'label', 'is_active'])
                ->map(fn (IntakeSender $s): array => [
                    'id' => $s->id, 'telegram_id' => $s->telegram_id,
                    'label' => $s->label, 'is_active' => (bool) $s->is_active,
                ])->values()->all(),
            'supervisors' => IntakePartySupervisor::query()
                ->where('classification_id', $classification->id)
                ->orderBy('name')
                ->get(['id', 'user_id', 'name', 'telegram_id', 'is_active'])
                ->map(fn (IntakePartySupervisor $s): array => [
                    'id' => $s->id, 'name' => $s->name,
                    'telegram_id' => $s->telegram_id, 'is_active' => (bool) $s->is_active,
                    // Whether the identity is the user's, so the SPA knows not
                    // to offer a manual editor the service would refuse. A flag
                    // rather than the user id: the screen needs the answer, not
                    // another table's key.
                    'is_user_backed' => $s->user_id !== null,
                ])->values()->all(),
            'operators' => DB::table('intake_operator_party as pivot')
                ->join('intake_operators as o', 'o.id', '=', 'pivot.intake_operator_id')
                ->leftJoin('users as u', 'u.id', '=', 'o.user_id')
                ->where('pivot.classification_id', $classification->id)
                ->orderBy('u.name')
                ->get(['o.id', 'o.telegram_id', 'o.is_active', 'u.name as user_name'])
                ->map(fn ($row): array => [
                    'id' => (int) $row->id, 'telegram_id' => (string) $row->telegram_id,
                    'name' => $row->user_name, 'is_active' => (bool) $row->is_active,
                ])->values()->all(),
            // "Routing is live" means: an active classification with a group.
            'routing_ready' => (bool) $classification->is_active && $classification->intake_group_id !== null,
        ];
    }

    /**
     * The pickers a classification's intake section needs.
     *
     * Senders are limited to those free to assign plus the ones already on this
     * classification: a sender belongs to one classification, so offering
     * another's would invite silently stealing it.
     *
     * @return array<string,mixed>
     */
    public function optionsFor(Classification $classification): array
    {
        return [
            'groups' => IntakeGroup::query()->orderBy('name')
                ->get(['id', 'name', 'telegram_chat_id', 'is_active'])
                ->map(fn (IntakeGroup $g): array => [
                    'id' => $g->id, 'name' => $g->name,
                    'telegram_chat_id' => $g->telegram_chat_id, 'is_active' => (bool) $g->is_active,
                ])->values()->all(),
            'senders' => IntakeSender::query()
                ->where(fn ($q) => $q->whereNull('classification_id')->orWhere('classification_id', $classification->id))
                ->orderBy('label')
                ->get(['id', 'telegram_id', 'label', 'is_active'])
                ->map(fn (IntakeSender $s): array => [
                    'id' => $s->id, 'telegram_id' => $s->telegram_id,
                    'label' => $s->label, 'is_active' => (bool) $s->is_active,
                ])->values()->all(),
            'operators' => DB::table('intake_operators as o')
                ->leftJoin('users as u', 'u.id', '=', 'o.user_id')
                ->orderBy('u.name')
                ->get(['o.id', 'o.telegram_id', 'o.is_active', 'u.name as user_name'])
                ->map(fn ($row): array => [
                    'id' => (int) $row->id, 'telegram_id' => (string) $row->telegram_id,
                    'name' => $row->user_name, 'is_active' => (bool) $row->is_active,
                ])->values()->all(),
            'assignable_users' => $this->assignableUsers(),

            /*
             * How many active people this page CANNOT make a supervisor, and
             * why — so a short list is not mistaken for a complete one.
             *
             * `users.role` is a single exclusive column and permissions resolve
             * by joining on it, so converting an employee or a billing user
             * would strip every role-granted permission they hold. No canonical
             * service converts a role: `invite()`, `finalizeInvitation()`,
             * `linkExistingUser()` and `provisionClassificationScope()` each
             * refuse a non-supervisor. Becoming a supervisor is an invitation,
             * and the screen says so instead of hiding the people it skipped.
             */
            'ineligible_user_count' => $this->ineligibleUserCount(),
            'ineligible_reason' => 'role_conflict',
        ];
    }

    /**
     * Managing Telegram routing is a different responsibility from managing the
     * account hierarchy, even though both act on one classification. Intake
     * configuration is gated on the classifications permission specifically —
     * an entities/places manager does not inherit it.
     */
    private function authorize(User $actor, string $area): void
    {
        if (! $this->permissions->hasExplicitPermission($actor, PlatformPermissionService::MASTER_DATA_CLASSIFICATIONS_MANAGE)) {
            $this->audit->denied('accounts', 'classification.intake_config.denied', $actor, ['area' => $area]);

            throw new InvalidArgumentException('permission_denied');
        }
    }

    /**
     * The identity a new supervisor record carries.
     *
     * Two shapes, one of which is deprecated. `user_id` names somebody the
     * platform already knows and everything else is derived from them, so the
     * record cannot disagree with the account that signs in to approve. The
     * typed `name` + `telegram_id` pair survives for the retired party
     * endpoint and goes with it.
     *
     * Linking is estate-wide-exclusive on purpose: a person gets ONE supervisor
     * record ever. `intake_submissions.approved_by_supervisor_id` points at its
     * primary key, so a second row would split one person's approval history
     * across two identities with nothing stored saying they are the same
     * person. This is the same rule `SupervisorIdentityService::linkExistingUser`
     * enforces as `user_already_linked`.
     *
     * What this deliberately does NOT do is grant authority. Approving needs a
     * `user_scope_grants` row as well as this record — see
     * `SupervisorApprovalController` — and provisioning that stays with the
     * admin-only supervisor-identity flow. Naming the user here fixes who the
     * record IS, not what they may do.
     *
     * @param  array<string,mixed>  $data
     * @return array{user:?User,user_id:?int,name:string,telegram_id:string}
     */
    private function supervisorIdentityFrom(array $data): array
    {
        /*
         * A Supervisor is a Platform User (2026-10-16). The typed name and chat
         * this also took made a record with no account behind it — a second,
         * independently editable Telegram id for a person, or for nobody — and
         * the deprecated party endpoint that still sent them is refused here
         * too. Rows made that way before stay as compatibility identities.
         */
        if (! array_key_exists('user_id', $data) || $data['user_id'] === null) {
            throw new InvalidArgumentException('supervisor_requires_user');
        }

        $user = User::query()->find((int) $data['user_id']);
        if ($user === null || $user->isDisabled()) {
            throw new InvalidArgumentException('supervisor_user_not_found');
        }
        /*
         * The role is not granted here, only used.
         *
         * Becoming a supervisor USER is an invitation: it creates the account
         * with the role, and the whole canonical flow is built on that. This
         * page decides which branch an existing supervisor covers. Promoting
         * somebody here would silently take away whatever their current role
         * grants them, and the scope provisioning would delete the grants
         * serving it.
         */
        if ($user->role !== User::ROLE_CLASSIFICATION_SUPERVISOR) {
            throw new InvalidArgumentException('supervisor_user_role_conflict');
        }
        if (IntakePartySupervisor::query()->where('user_id', $user->id)->exists()) {
            throw new InvalidArgumentException('supervisor_user_already_linked');
        }

        return [
            'user' => $user,
            'user_id' => (int) $user->id,
            'name' => (string) $user->name,
            // The bot's own unique key cannot be null. The reserved placeholder
            // is the established stand-in — no real chat id collides with it and
            // no matcher accepts it — and `linkTelegram` replaces it in place.
            'telegram_id' => $user->telegram_chat_id ?? 'pending:'.$user->id,
        ];
    }

    /** Does a Platform User hold this chat, or an identity other than this row answer to it? */
    private function chatIsTaken(string $chatId, IntakePartySupervisor $except): bool
    {
        return User::query()->where('telegram_chat_id', $chatId)->exists()
            || IntakeSender::query()->where('telegram_id', $chatId)->exists()
            || IntakeOperator::query()->where('telegram_id', $chatId)->exists()
            || IntakePartySupervisor::query()->where('telegram_id', $chatId)->whereKeyNot($except->getKey())->exists();
    }

    /**
     * The platform users who could become a supervisor of this classification.
     *
     * Holders of the supervisor role, minus the two groups the write would
     * refuse anyway: disabled accounts, and anyone who already holds a
     * supervisor record. Excluding those is not a filter that hides an option —
     * it is the same rule `supervisorIdentityFrom()` enforces, applied early so
     * the selector cannot offer a choice that 422s.
     *
     * The role filter is the same one: this page assigns a branch to an
     * existing supervisor, and the account itself is created by invitation.
     *
     * Nothing is capped. Every other list this endpoint returns is complete
     * too, and a silently truncated page of people is exactly how a selector
     * ends up "missing" somebody who is really there.
     *
     * @return list<array<string,mixed>>
     */
    private function assignableUsers(): array
    {
        $linked = IntakePartySupervisor::query()
            ->whereNotNull('user_id')->pluck('user_id')->all();

        return User::query()
            ->where('role', User::ROLE_CLASSIFICATION_SUPERVISOR)
            ->whereNull('disabled_at')
            ->when($linked !== [], fn ($q) => $q->whereNotIn('id', $linked))
            ->orderBy('name')
            ->get(['id', 'name', 'email', 'telegram_chat_id'])
            // Enough to tell two people with one name apart, and nothing more:
            // no role, no permissions, no 2FA state, no password material.
            ->map(fn (User $u): array => [
                'id' => (int) $u->id,
                'name' => (string) $u->name,
                'email' => (string) $u->email,
                'telegram_chat_id' => $u->telegram_chat_id,
            ])->values()->all();
    }

    /**
     * Active people who hold another role, and so cannot be selected here.
     *
     * A count rather than a list: the reason is the same for all of them and
     * naming everybody would turn a footnote into a second directory.
     */
    private function ineligibleUserCount(): int
    {
        return User::query()
            ->whereNull('disabled_at')
            ->where('role', '!=', User::ROLE_CLASSIFICATION_SUPERVISOR)
            ->count();
    }

    private function findSupervisor(Classification $classification, int $supervisorId): IntakePartySupervisor
    {
        $supervisor = IntakePartySupervisor::query()
            ->where('classification_id', $classification->id)
            ->whereKey($supervisorId)->first();

        if ($supervisor === null) {
            throw new InvalidArgumentException('supervisor_not_found');
        }

        return $supervisor;
    }

    /**
     * The party id to stamp on rows that still carry the deprecated column.
     *
     * Only for the compatibility window — the column is dropped in the contract
     * release along with this method. Returns null when no party maps here,
     * which is already the case for any classification created after the merge.
     */
    private function legacyPartyId(Classification $classification): ?int
    {
        return DB::table('intake_parties')
            ->where('classification_id', $classification->id)
            ->value('id');
    }
}
