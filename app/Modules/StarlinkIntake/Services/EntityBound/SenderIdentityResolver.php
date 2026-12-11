<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\EntityBound;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Services\UserAssignmentService;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakePartySupervisor;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Modules\StarlinkIntake\Services\OperatorHierarchyScopeResolver;

/**
 * Turns "whoever sent this" into a fully resolved SenderIdentity, or refuses.
 *
 * Two entry points, one answer. Telegram identifies a person by chat id; the
 * web identifies them by an authenticated session, which is a stronger claim.
 * The identification step therefore differs and **nothing after it does** —
 * both paths run the same invariants against the same live rows, so a sender
 * cannot be entitled to something on one surface and not the other.
 *
 * ## What is never used to identify anybody
 *
 * Display name. Label. Email similarity. Telegram username. Transliteration.
 * Any fuzzy or partial comparison. A display name is chosen by its owner and is
 * not evidence of who they are. The only accepted links are an exact
 * `users.telegram_chat_id` match and an authenticated session.
 *
 * ## Fail closed
 *
 * Every refusal returns null with a machine-readable reason for the audit
 * trail. The reason never reaches the sender: a message that explained *why*
 * would tell an unlinked chat whether a given sender exists.
 */
final readonly class SenderIdentityResolver
{
    public const DENY_UNKNOWN_CHAT = 'unknown_chat';

    public const DENY_NOT_A_SENDER = 'user_not_a_sender';

    public const DENY_DISABLED = 'user_disabled';

    public const DENY_NO_COMPATIBILITY_ROW = 'sender_record_missing';

    public const DENY_INACTIVE_COMPATIBILITY_ROW = 'sender_record_inactive';

    public const DENY_ASSIGNMENT_UNUSABLE = 'assignment_unusable';

    public const DENY_ASSIGNMENT_MISMATCH = 'assignment_entity_mismatch';

    public const DENY_ENTITY_INACTIVE = 'entity_inactive';

    public const DENY_CLASSIFICATION_INACTIVE = 'classification_inactive';

    public const DENY_OPERATOR_INACTIVE = 'operator_inactive';

    public const DENY_OPERATOR_SCOPE_MISSING = 'operator_scope_missing';

    public function __construct(
        private UserAssignmentService $assignments,
        private OperatorHierarchyScopeResolver $operatorScope,
    ) {}

    /**
     * The sender behind a Telegram chat id.
     *
     * @return array{identity:?SenderIdentity,reason:?string}
     */
    public function fromTelegramChat(string $chatId): array
    {
        // Exact match only, and shaped like a chat id before it reaches the
        // query — a chat id is digits, and anything else is not a near miss to
        // be tolerated.
        if (preg_match('/^-?\d{1,32}$/', $chatId) !== 1) {
            return $this->deny(self::DENY_UNKNOWN_CHAT);
        }

        $user = User::query()->where('telegram_chat_id', $chatId)->first();
        if ($user === null) {
            return $this->deny(self::DENY_UNKNOWN_CHAT);
        }

        return $this->fromUser($user);
    }

    /**
     * The sender behind an authenticated platform user.
     *
     * The user row is re-read from the database rather than trusted from the
     * session, so a role change, a disablement or a revoked assignment takes
     * effect on the next request instead of at the next login.
     *
     * @return array{identity:?SenderIdentity,reason:?string}
     */
    public function fromUser(User $actor): array
    {
        $user = User::query()->whereKey($actor->getKey())->first();
        if ($user === null) {
            return $this->deny(self::DENY_UNKNOWN_CHAT);
        }
        if ($user->isDisabled()) {
            return $this->deny(self::DENY_DISABLED);
        }
        $operator = $this->activeOperator($user);
        if (! in_array($user->role, [User::ROLE_SENDER, User::ROLE_CLASSIFICATION_SUPERVISOR], true)
            && $operator === null) {
            return $this->deny(self::DENY_NOT_A_SENDER);
        }

        if ($operator !== null
            && ! in_array($user->role, [User::ROLE_SENDER, User::ROLE_CLASSIFICATION_SUPERVISOR], true)) {
            return $this->operatorIdentity($user, $operator);
        }

        /*
         * A classification supervisor files on behalf of the branch it
         * supervises, and takes a different road to the same object.
         *
         * `RequestDestinationService` has always said so — "a classification
         * supervisor holds `classification_id` grants, and gets the active
         * Entities inside them. They submit on behalf of the branch they
         * supervise." What contradicted it was this method: it required the
         * `sender` role and an entity-level assignment, so a supervisor was
         * refused several frames before the service that was built to accept
         * them ever ran.
         *
         * Two things differ, and only two. There is no `intake_senders` row —
         * that table is the Telegram chat allow-list for senders, and adding a
         * supervisor to it would give them a second, weaker route to an
         * authority they already hold. And there is no single Entity: a
         * classification holds several, so the branch is chosen per request by
         * the code they send. `RequestRoutingStateMachine::start()` already
         * asks for an Entity code whenever more than one is authorised, so
         * nothing new is needed there.
         *
         * What does NOT differ is authorisation. The routing machine and
         * `authorizeFinalDestination()` re-read this user's grants for every
         * step and every write, so a supervisor reaching this point has been
         * given no authority — only the chance to ask for some.
         */
        if ($user->role === User::ROLE_CLASSIFICATION_SUPERVISOR) {
            return $this->supervisorIdentity($user);
        }

        // The compatibility row is required, but it is not the authority. It is
        // matched by `user_id` — the link Phase 2 established — never by chat
        // id or label, so a chat re-pointed at somebody else cannot carry the
        // old person's entitlements with it.
        $sender = IntakeSender::query()->where('user_id', $user->getKey())->first();
        if ($sender === null) {
            return $this->deny(self::DENY_NO_COMPATIBILITY_ROW);
        }
        if (! $sender->is_active) {
            return $this->deny(self::DENY_INACTIVE_COMPATIBILITY_ROW);
        }

        // The entity comes from the platform assignment, which is the same
        // authority the account scope resolver uses. Missing, duplicated, at
        // the wrong level or deactivated all resolve to null and deny.
        $scope = $this->assignments->scopeFor($user);
        $entityIds = $scope === null ? [] : ($scope['entity_ids'] ?? []);
        $entityId = count($entityIds) === 1 ? $entityIds[0] : null;
        if (count($entityIds) > 1) {
            $entity = Entity::query()->with('classification')->find((int) $entityIds[0]);
            if ($entity === null || $entity->classification === null) {
                return $this->deny(self::DENY_ASSIGNMENT_UNUSABLE);
            }

            return [
                'identity' => new RequestInitiatorIdentity(
                    $user,
                    $sender,
                    null,
                    $entity->classification,
                    'sender',
                ),
                'reason' => null,
            ];
        }
        if ($entityId === null) {
            return $this->deny(self::DENY_ASSIGNMENT_UNUSABLE);
        }

        // And the compatibility row has to agree with it. Two different answers
        // to "which branch is this sender in" is not a thing to pick between.
        if ($sender->entity_id !== null && (int) $sender->entity_id !== (int) $entityId) {
            return $this->deny(self::DENY_ASSIGNMENT_MISMATCH);
        }

        $entity = Entity::query()->with('classification')->whereKey($entityId)->first();
        if ($entity === null) {
            return $this->deny(self::DENY_ASSIGNMENT_UNUSABLE);
        }
        if (! $entity->is_active) {
            return $this->deny(self::DENY_ENTITY_INACTIVE);
        }

        $classification = $entity->classification;
        if ($classification === null || ! $classification->is_active) {
            return $this->deny(self::DENY_CLASSIFICATION_INACTIVE);
        }

        return [
            'identity' => new SenderIdentity($user, $sender, $entity, $classification),
            'reason' => null,
        ];
    }

    /**
     * The identity of somebody whose authority is a whole classification.
     *
     * @return array{identity:?SenderIdentity,reason:?string}
     */
    private function supervisorIdentity(User $user): array
    {
        /*
         * Exactly one classification, or nothing.
         *
         * `authorizedEntitiesFor()` applies the same rule and returns an empty
         * set for a supervisor holding two, so accepting one here would produce
         * an identity that could never reach a destination — a refusal three
         * screens later instead of at the door.
         */
        $scope = $this->assignments->scopeFor($user);
        $ids = $scope === null ? [] : ($scope['classification_ids'] ?? []);
        if (count($ids) !== 1) {
            return $this->deny(self::DENY_ASSIGNMENT_UNUSABLE);
        }

        /*
         * No `is_active` check here, deliberately.
         *
         * `scopeFor()` runs `problemsFor()` first and returns null for a
         * deactivated target, so this method is never reached with an inactive
         * classification. A check here would read as protection and could never
         * fail — the kind of line that survives a refactor and is trusted.
         */
        $classification = Classification::query()->whereKey($ids[0])->first();
        if ($classification === null) {
            return $this->deny(self::DENY_ASSIGNMENT_UNUSABLE);
        }

        $supervisor = IntakePartySupervisor::query()
            ->where('user_id', $user->id)
            ->where('telegram_id', $user->telegram_chat_id)
            ->where('is_active', true)
            ->first();
        if ($supervisor === null || (int) $supervisor->classification_id !== (int) $classification->id) {
            return $this->deny(self::DENY_NO_COMPATIBILITY_ROW);
        }

        return [
            'identity' => new RequestInitiatorIdentity(
                $user,
                null,
                null,
                $classification,
                'classification_supervisor',
                $supervisor,
            ),
            'reason' => null,
        ];
    }

    /** @return array{identity:?RequestInitiatorIdentity,reason:?string} */
    private function operatorIdentity(User $user, IntakeOperator $operator): array
    {
        // One definition of "which classifications", shared with the
        // destination service, the importer and the request centre. The
        // identity carries a Classification only when there is exactly one to
        // carry — with several the branch is chosen per request, by the code
        // the operator sends, and naming one here would be choosing for them.
        $classifications = $this->operatorScope->classificationsFor($user);
        if ($classifications->isEmpty()) {
            return $this->deny(self::DENY_OPERATOR_SCOPE_MISSING);
        }

        return [
            'identity' => new RequestInitiatorIdentity(
                $user,
                null,
                null,
                $classifications->count() === 1 ? $classifications->first() : null,
                'operator',
                null,
                $operator,
            ),
            'reason' => null,
        ];
    }

    private function activeOperator(User $user): ?IntakeOperator
    {
        return $this->operatorScope->chatBoundOperatorFor($user);
    }

    /** @return array{identity:null,reason:string} */
    private function deny(string $reason): array
    {
        return ['identity' => null, 'reason' => $reason];
    }
}
