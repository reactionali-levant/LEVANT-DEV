<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\UserScopeGrant;
use Illuminate\Support\Collection;

/**
 * The assignment a scoped role must have, and whether it is sound.
 *
 * A classification supervisor belongs to exactly one Classification; a sender
 * belongs to one or more Entities and derives its Classification from them.
 * Both are expressed as `user_scope_grants` rows — the same table the account
 * scope already reads — so an assignment and a visibility grant are the same
 * fact rather than two that can disagree. That is also why the generic scope
 * surfaces (`ScopeGrantService`) may not write these rows at all.
 *
 * Everything here fails closed. A role that requires an assignment and has
 * none, has two, has one at the wrong level, or points at a deactivated record
 * resolves to *no* rows. The alternative — treating a missing assignment as
 * unrestricted — is the null-means-all mistake, and it is the one that turns a
 * misconfiguration into a data breach rather than a support ticket.
 *
 * This service reads. It does not create or repair assignments: the Sender
 * and Supervisor invitation and management workflows (`SenderIdentityService`,
 * `SupervisorIdentityService`) write them.
 */
final readonly class UserAssignmentService
{
    /** Reasons an assignment is unusable. Stable strings — the verifier prints them. */
    public const MISSING = 'missing_assignment';

    public const DUPLICATE = 'duplicate_assignment';

    public const WRONG_LEVEL = 'wrong_level_assignment';

    /**
     * Defence in depth. `user_scope_grants` has foreign keys onto every
     * hierarchy level and they cascade, so deleting a classification removes
     * the grant with it rather than orphaning it — which is itself the reason a
     * destructive hierarchy reset would silently destroy every assignment. This
     * branch exists for the case where those keys are not enforced.
     */
    public const TARGET_MISSING = 'assignment_target_missing';

    public const TARGET_INACTIVE = 'assignment_target_inactive';

    public const PARENT_INACTIVE = 'assignment_parent_inactive';

    /** True when this user's role gets its account visibility from an assignment. */
    public function requiresAssignment(User $user): bool
    {
        return isset(User::ROLE_ASSIGNMENT_COLUMN[$user->role]);
    }

    /**
     * Why this user's assignment cannot be used, or an empty list when it can.
     *
     * A role that needs no assignment always returns an empty list, including
     * when it happens to hold grant rows — an admin with a stray grant is not
     * misconfigured, the grant is simply redundant.
     *
     * @return list<string>
     */
    public function problemsFor(User $user): array
    {
        $column = User::ROLE_ASSIGNMENT_COLUMN[$user->role] ?? null;
        if ($column === null) {
            return [];
        }

        $grants = $this->grantsFor($user);
        if ($grants->isEmpty()) {
            return [self::MISSING];
        }

        /*
         * A sender may now be assigned to more than one Entity.
         *
         * This used to return DUPLICATE for a second grant, and that was the
         * single assumption blocking the requirement — the storage was always
         * capable of it (`user_scope_grants` is unique on the four-tuple, and
         * `AccountScopeResolver` already reads the rows as a set). It was this
         * reader that called a legitimate second branch a misconfiguration.
         *
         * A supervisor is still exactly one Classification. That is not
         * timidity: `intake_submissions.approved_by_supervisor_id` and the
         * Request Center's whole view resolution assume one, and widening it
         * here without widening those would produce a supervisor who can file
         * for two branches and approve for one.
         */
        /*
         * A supervisor holds exactly one Classification, and more than one
         * fails closed.
         *
         * Not `classification_ids[0]`, ever. Taking the first of several would
         * hand somebody authority over a branch nobody assigned them, chosen by
         * insertion order. Refusing is the only safe reading of an assignment
         * that contradicts itself, and the readiness verifier surfaces it so it
         * gets repaired rather than silently tolerated.
         *
         * Widening the supervisor to several Classifications is a separate
         * change: `intake_submissions.approved_by_supervisor_id`, the Request
         * Center's view resolution, the assignment screens, the filters and the
         * verifier all assume one, and doing it here would produce a supervisor
         * who can file for two branches and approve for one.
         */
        if ($user->role !== User::ROLE_SENDER && $grants->count() > 1) {
            return [self::DUPLICATE];
        }

        // Every grant must be at the right level. One row at the wrong level
        // among several correct ones is still an assignment nobody made.
        foreach ($grants as $grant) {
            if ($grant->getAttribute($column) === null) {
                return [self::WRONG_LEVEL];
            }
        }

        if ($user->role !== User::ROLE_SENDER) {
            return $this->classificationTargetProblems((int) $grants->first()->classification_id);
        }

        /*
         * Every Entity a sender holds must be usable.
         *
         * Not "at least one". A sender with a live Entity and a deactivated one
         * is misconfigured, and reporting them as fine because one works is how
         * a revoked branch stays half-present — the verifier would pass and the
         * bot would silently offer one fewer destination than the operator
         * expects.
         */
        foreach ($grants as $grant) {
            $problems = $this->senderTargetProblems((int) $grant->entity_id);
            if ($problems !== []) {
                return $problems;
            }
        }

        return [];
    }

    /**
     * The hierarchy ids this user's assignment resolves to, or null when it is
     * unusable for any of the reasons above.
     *
     * A supervisor resolves to its classification; a sender resolves to its
     * entities. Neither ever resolves to a distribution place — the assignment
     * model has no level below entity.
     *
     * @return array{classification_ids:list<int>,entity_ids:list<int>}|null
     */
    public function scopeFor(User $user): ?array
    {
        if ($this->problemsFor($user) !== []) {
            return null;
        }

        $grants = $this->grantsFor($user);
        if ($grants->isEmpty()) {
            return null;
        }

        // All of them, not the first. A sender assigned to two branches sees
        // the accounts of both, and taking `[0]` was the same single-entity
        // assumption in a different place.
        return $user->role === User::ROLE_SENDER
            ? [
                'classification_ids' => [],
                /*
                 * `unique()` here is defensive only, and it is important that
                 * it is read that way.
                 *
                 * Duplicates are prevented by `user_scope_grant_key_unique` on
                 * `(user_id, scope_key)`, which is a real constraint the
                 * database enforces against concurrent writers. This call
                 * cannot be the protection: it runs after the rows exist, and
                 * a reader that tidies its own input leaves the assignment
                 * screen, the delete path and the audit trail all counting
                 * wrong.
                 *
                 * It stays because a defensive filter that costs nothing is
                 * worth having on the path that feeds a Telegram prompt.
                 */
                'entity_ids' => $grants->pluck('entity_id')->filter()
                    ->map(fn ($id): int => (int) $id)->unique()->values()->all(),
            ]
            : [
                'classification_ids' => [(int) $grants->first()->classification_id],
                'entity_ids' => [],
            ];
    }

    /**
     * The one classification this user files under, or null when there is not
     * exactly one.
     *
     * For a supervisor that is their assignment. For a sender it is derived
     * from their Entities rather than stored twice — and null when they hold
     * Entities in more than one Classification, because there is then no single
     * answer and inventing one would file requests under a branch the sender
     * was never assigned to.
     *
     * A caller that needs the classification of a *specific* request must take
     * it from the resolved destination, not from here. This exists for the
     * screens that legitimately have one context.
     */
    public function classificationIdFor(User $user): ?int
    {
        if ($this->problemsFor($user) !== []) {
            return null;
        }

        $grants = $this->grantsFor($user);
        if ($grants->isEmpty()) {
            return null;
        }
        if ($user->role !== User::ROLE_SENDER) {
            return (int) $grants->first()->classification_id;
        }

        $classificationIds = Entity::query()
            ->whereIn('id', $grants->pluck('entity_id')->filter()->all())
            ->pluck('classification_id')
            ->unique()
            ->values();

        return $classificationIds->count() === 1 ? (int) $classificationIds->first() : null;
    }

    /**
     * Every Entity a sender is assigned to, as ids.
     *
     * Empty for any other role and for an unusable assignment. Callers that
     * need the Entity *records*, or that need them filtered by what may be
     * submitted against, should use `RequestDestinationService` — this is the
     * raw assignment and says nothing about active state.
     *
     * @return list<int>
     */
    public function entityIdsFor(User $user): array
    {
        return $this->scopeFor($user)['entity_ids'] ?? [];
    }

    /** @return Collection<int,UserScopeGrant> */
    private function grantsFor(User $user): Collection
    {
        return UserScopeGrant::query()->where('user_id', $user->id)->get();
    }

    /** @return list<string> */
    private function classificationTargetProblems(int $classificationId): array
    {
        $classification = Classification::query()->find($classificationId);
        if ($classification === null) {
            return [self::TARGET_MISSING];
        }

        return $classification->is_active ? [] : [self::TARGET_INACTIVE];
    }

    /** @return list<string> */
    private function senderTargetProblems(int $entityId): array
    {
        $entity = Entity::query()->with('classification')->find($entityId);
        if ($entity === null) {
            return [self::TARGET_MISSING];
        }
        if (! $entity->is_active) {
            return [self::TARGET_INACTIVE];
        }
        // A live entity under a dead classification is still unusable: the
        // branch it files into no longer exists operationally.
        if ($entity->classification === null || ! $entity->classification->is_active) {
            return [self::PARENT_INACTIVE];
        }

        return [];
    }
}
