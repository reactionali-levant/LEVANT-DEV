<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * The single authority for what an Intake Operator may reach.
 *
 * An operator's authority is `intake_operator_party`, with one deliberate
 * exception: the Hermes org-wide operator's `operates_all_classifications` flag
 * (see `heldClassificationIdsFor()`/`holdsClassification()`). They hold no
 * `user_scope_grants`, no `starlink-accounts.view` and no role that confers a
 * branch — which is why `AccountScopeResolver`, the account-viewing authority,
 * resolves every operator to zero rows and must never be used here.
 *
 * ## Why this class exists
 *
 * The pivot is multi-classification and always has been, but "is this user an
 * active operator, and which classifications do they hold" was answered in five
 * places that disagreed with each other:
 *
 *   RequestDestinationService  user + chat binding + active + active parent
 *   SenderIdentityResolver     user + chat binding + active
 *   SmartImportScope           user + active                    (no binding)
 *   RequestCenterService       user + active                    (no binding,
 *                                                                no parent check)
 *   SubmissionStatusService    user + active                    (no binding)
 *
 * Every disagreement is a surface where the same person is authorised in one
 * place and refused in another. They are consolidated here, and the two
 * genuinely different questions inside them are given two different names
 * rather than a flag — see `operatorFor()` and `chatBoundOperatorFor()`.
 *
 * ## The chain is a chain
 *
 * Classification -> Entity -> Distribution Place. A child is never authorised
 * while its parent is missing: every entity query is bounded by the held
 * classifications in SQL, and every place query is bounded by an entity that
 * has already passed that bound. So revoking a Classification makes its
 * Entities and their Places ineffective in the same instant, with no stale
 * child row able to survive the parent — there is no child row to go stale,
 * because the child set is derived rather than stored.
 *
 * ## Nothing here is cached
 *
 * Deliberately. Authority is re-read on every call because a Telegram exchange
 * spans minutes and a revocation inside that window has to take effect on the
 * next message, not at the next deploy. A cache is the mechanism by which a
 * revoked operator keeps working, and this feature has no performance problem
 * that would justify one.
 */
final readonly class OperatorHierarchyScopeResolver
{
    // -----------------------------------------------------------------------
    // Who is an operator
    // -----------------------------------------------------------------------

    /**
     * The operator row behind an authenticated platform user, or null.
     *
     * For the web: the person proved who they are with a session and two
     * factors, so their Telegram binding is not evidence this question needs.
     *
     * A disabled user is nobody, whatever rows they hold — checked here rather
     * than only at each entry point, because "the operator row is still active"
     * and "the person may still act" are different facts and a disabled
     * employee keeps the first one.
     */
    public function operatorFor(?User $user): ?IntakeOperator
    {
        if ($user === null || $user->isDisabled()) {
            return null;
        }

        return IntakeOperator::query()
            ->where('user_id', $user->getKey())
            ->where('is_active', true)
            ->first();
    }

    /**
     * The same operator, additionally bound to the chat they are speaking from.
     *
     * Telegram identifies a person BY their chat id, so the binding is the
     * whole identification: `intake_operators.telegram_id` must equal the
     * linked `users.telegram_chat_id`. A chat re-pointed at somebody else
     * cannot carry the previous person's entitlements with it.
     *
     * Separate method rather than a boolean argument on the one above. A flag
     * at a call site says nothing about which surface is calling, and the
     * failure mode — passing `false` from a Telegram handler — is invisible in
     * a diff.
     */
    public function chatBoundOperatorFor(?User $user): ?IntakeOperator
    {
        $operator = $this->operatorFor($user);
        if ($operator === null) {
            return null;
        }

        $chatId = trim((string) ($user?->telegram_chat_id ?? ''));

        return $chatId !== '' && (string) $operator->telegram_id === $chatId ? $operator : null;
    }

    // -----------------------------------------------------------------------
    // Classifications
    // -----------------------------------------------------------------------

    /**
     * Every ACTIVE classification this operator may act inside, ordered by id.
     *
     * @return Collection<int,Classification>
     */
    public function classificationsFor(?User $user): Collection
    {
        $operator = $this->operatorFor($user);
        if ($operator === null) {
            return new Collection;
        }

        // Deliberately NOT widened by `operates_all_classifications`. This is the
        // FILING authority — it decides where a request may be submitted and
        // feeds the trusted-initiator policy and Smart Import. The org-wide flag
        // widens only the WORK/close scope (`heldClassificationIdsFor()`,
        // `holdsClassification()`), never filing: the automated operator works
        // approved requests, it does not become a trusted initiator or a bulk
        // importer in every branch. See the "two names rather than a flag" note
        // at the top of this class.
        return $operator->assignedClassifications()
            ->where('classifications.is_active', true)
            ->orderBy('classifications.id')
            ->get();
    }

    /** @return list<int> */
    public function classificationIdsFor(?User $user): array
    {
        return $this->classificationsFor($user)
            ->map(static fn (Classification $c): int => (int) $c->getKey())
            ->values()
            ->all();
    }

    /** Whether this operator may act inside a classification right now. */
    public function canAccessClassification(?User $user, ?int $classificationId): bool
    {
        return $classificationId !== null
            && in_array($classificationId, $this->classificationIdsFor($user), true);
    }

    /**
     * Whether the ASSIGNMENT ROW exists, regardless of the classification's
     * active state.
     *
     * Not a synonym for `canAccessClassification()` and not interchangeable
     * with it. Filing a new request into a deactivated branch is refused;
     * finishing the requests already inside one is not, because deactivating a
     * classification must not strand its in-flight work with nobody able to
     * close it.
     *
     * The half this shares with the stricter method is the half that matters:
     * a REVOKED assignment fails both. This relaxes the parent's own state,
     * never the operator's authority over it.
     */
    public function holdsClassification(?User $user, ?int $classificationId): bool
    {
        $operator = $this->operatorFor($user);
        if ($operator === null || $classificationId === null) {
            return false;
        }

        // Org-wide: holds any classification that exists, in any state — the
        // same "finish in-flight work even in a retired branch" semantics the
        // pivot gives a human, extended to the whole estate.
        if ($operator->operates_all_classifications) {
            return Classification::query()->whereKey($classificationId)->exists();
        }

        return $operator->assignedClassifications()
            ->where('classifications.id', $classificationId)
            ->exists();
    }

    /**
     * The held classifications as ids, regardless of the classifications' state
     * — the pivot rows, or EVERY classification for the org-wide operator.
     *
     * The plural of `holdsClassification()`, and it exists for the same reason:
     * the operations dashboard attributes workload, and a request sitting in a
     * branch that was retired last week is still somebody's to close. Never use
     * this to decide whether something may be FILED — that is
     * `classificationIdsFor()`, which is the one that also demands an active
     * parent, and which `operates_all_classifications` deliberately does NOT
     * widen.
     *
     * This method and `holdsClassification()` are the ONLY two the flag widens,
     * and both feed WORK/close authority (claim, complete, supplier-task,
     * analytics, bot) — not just the read endpoint. So the org-wide flag confers
     * estate-wide work authority on the identity itself; the Hermes operator is
     * therefore provisioned as a non-interactive, credential-less, Telegram-less
     * bearer identity (OPERATIONS.md § 2), so no claim/complete reaches those
     * other surfaces in Phase 1. `intake:verify-identities` warns on drift.
     *
     * @return list<int>
     */
    public function heldClassificationIdsFor(?User $user): array
    {
        $operator = $this->operatorFor($user);
        if ($operator === null) {
            return [];
        }

        if ($operator->operates_all_classifications) {
            return Classification::query()
                ->orderBy('id')
                ->pluck('id')
                ->map(static fn ($id): int => (int) $id)
                ->values()
                ->all();
        }

        return $operator->assignedClassifications()
            ->orderBy('classifications.id')
            ->pluck('classifications.id')
            ->map(static fn ($id): int => (int) $id)
            ->values()
            ->all();
    }

    // -----------------------------------------------------------------------
    // Entities, inside the held classifications
    // -----------------------------------------------------------------------

    /**
     * Every active Entity this operator may reach, optionally narrowed to one
     * classification.
     *
     * `$classificationId` is a NARROWING, never a widening: an id the operator
     * does not hold produces an empty set rather than being ignored, so a
     * forged value cannot fall back to "all of mine".
     *
     * @return Collection<int,Entity>
     */
    public function entitiesFor(?User $user, ?int $classificationId = null): Collection
    {
        $held = $this->classificationIdsFor($user);
        if ($held === []) {
            return new Collection;
        }

        if ($classificationId !== null) {
            if (! in_array($classificationId, $held, true)) {
                return new Collection;
            }
            $held = [$classificationId];
        }

        return Entity::query()
            ->with('classification')
            ->where('is_active', true)
            ->whereIn('classification_id', $held)
            ->orderBy('id')
            ->get();
    }

    public function canAccessEntity(?User $user, ?int $entityId): bool
    {
        if ($entityId === null) {
            return false;
        }

        return $this->entitiesFor($user)->contains(
            static fn (Entity $entity): bool => (int) $entity->getKey() === $entityId
        );
    }

    // -----------------------------------------------------------------------
    // Places, inside a chosen Entity
    // -----------------------------------------------------------------------

    /**
     * Every active Place the given Entity may currently use, for this operator.
     *
     * Read from `entity_distribution_place_assignments` — the authoritative
     * Entity/Place M2M this feature reuses rather than duplicates. The
     * `distribution_places.entity_id` column records where a Place came from,
     * not where it may be used, and a shared depot serving fifty branches has
     * one origin and fifty assignments.
     *
     * Returns an empty set when the Entity is not one this operator may reach,
     * so a caller that forgets to check the Entity first still cannot widen
     * anything.
     *
     * @return Collection<int,DistributionPlace>
     */
    public function distributionPlacesFor(?User $user, Entity $entity): Collection
    {
        if (! $this->canAccessEntity($user, (int) $entity->getKey())) {
            return new Collection;
        }

        return DistributionPlace::query()
            ->where('is_active', true)
            ->whereExists(function ($query) use ($entity): void {
                $query->selectRaw('1')
                    ->from('entity_distribution_place_assignments as epa')
                    ->whereColumn('epa.distribution_place_id', 'distribution_places.id')
                    ->where('epa.entity_id', $entity->getKey())
                    ->where('epa.is_active', true);
            })
            ->orderBy('id')
            ->get();
    }

    /**
     * Whether the PAIR is reachable.
     *
     * The entity is context, not a hint. A Place the operator can legitimately
     * reach through a different Entity is still refused against this one — the
     * destination is the pair, and "it is one of mine" is not the question.
     */
    public function canAccessDistributionPlace(?User $user, ?int $entityId, ?int $placeId): bool
    {
        if ($entityId === null || $placeId === null) {
            return false;
        }

        $entity = Entity::query()->whereKey($entityId)->first();
        if ($entity === null) {
            return false;
        }

        return $this->distributionPlacesFor($user, $entity)->contains(
            static fn (DistributionPlace $place): bool => (int) $place->getKey() === $placeId
        );
    }

    // -----------------------------------------------------------------------
    // Progressive selection
    // -----------------------------------------------------------------------

    /**
     * The classification to use without asking, when there is exactly one.
     *
     * Null for zero and null for several, and the caller has to tell those
     * apart — `requiresClassificationChoice()` answers the second. Asking
     * somebody to confirm their only branch trains them to tap without reading,
     * and the tap that matters looks identical.
     */
    public function autoSelectedClassificationFor(?User $user): ?Classification
    {
        $classifications = $this->classificationsFor($user);

        return $classifications->count() === 1 ? $classifications->first() : null;
    }

    /** Whether there is a real decision to put to this operator. */
    public function requiresClassificationChoice(?User $user): bool
    {
        return $this->classificationsFor($user)->count() > 1;
    }

    /**
     * The active held classification ids as a SUBQUERY.
     *
     * Returned as a query rather than an array so a caller's `whereIn` stays a
     * single statement: the set is read at the same instant as the rows it
     * filters, and there is no window in which an assignment is revoked between
     * the two.
     *
     * Null when the user is not an operator at all. Callers must read that as
     * "no rows", never as "no filter" — a null that reaches a `when()` and
     * quietly skips the clause is the shape this whole class exists to prevent.
     */
    public function activeClassificationIdsQuery(?User $user): ?Builder
    {
        $operator = $this->operatorFor($user);
        if ($operator === null) {
            return null;
        }

        // Deliberately NOT widened by `operates_all_classifications`: this is a
        // FILING-scope query (see `classificationsFor()`), read by
        // RequestDestinationService and the trusted-initiator policy. The
        // org-wide flag widens only the work/close scope, never filing.
        return Classification::query()
            ->select('classifications.id')
            ->where('classifications.is_active', true)
            ->whereIn('classifications.id', function ($pivot) use ($operator): void {
                // `whereNotNull` because the pivot's classification FK is
                // nullOnDelete: a deleted classification would otherwise leave a
                // row whose null id is not an id anybody holds.
                $pivot->select('classification_id')
                    ->from('intake_operator_party')
                    ->where('intake_operator_id', $operator->getKey())
                    ->whereNotNull('classification_id');
            });
    }
}
