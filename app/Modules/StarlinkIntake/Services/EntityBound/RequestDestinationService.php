<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\EntityBound;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\Accounts\Services\AccountIdentifierResolution;
use App\Modules\Accounts\Services\AccountIdentifierResolver;
use App\Modules\Accounts\Services\DistributionPlacePublicCodeService;
use App\Modules\Accounts\Services\EntityPublicCodeService;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Modules\StarlinkIntake\Services\OperatorHierarchyScopeResolver;
use App\Platform\Auth\Services\PlatformPermissionService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * Where a request may be filed, and by whom.
 *
 * One service, because this is one decision. Spread across the Telegram
 * handlers, the web submission flow and the readiness verifier it would be
 * three implementations of the same authorisation rule, and the day they
 * disagree is the day one of them is wrong in a direction nobody notices.
 *
 * ## The Entity is the authority; the Place is optional metadata
 *
 * Classification → Entity is the hierarchy a request is authorised by, and the
 * Entity is its lowest mandatory level (owner, 2026-10-20). A Distribution
 * Place — «الجهة الفرعية» — says where inside an Entity a device is used. It
 * never decides whether a request belongs to the person filing it: an Entity
 * with no Place is a destination, and an account whose Place is missing,
 * deactivated or no longer assigned is still the Entity's account. Every
 * "may this person file here" answer below is asked of the Entity alone.
 *
 * When a Place IS named it is held to the pair `(entity_id,
 * distribution_place_id)` — never the Place alone, and never accepted unless
 * the Place is actively assigned to that Entity. A Distribution Place may
 * serve several Entities — a shared depot, a school used by two branches — so
 * `place -> entity` is a guess. The specific failure: a sender assigned to
 * Entity A and Entity B picks a Place both share, and the request is filed
 * against whichever Entity the Place's own column happens to name. The
 * selected Entity is part of the destination and stays fixed from the moment
 * it is chosen; a Place can neither widen nor move it.
 *
 * None of this is the platform's view scope. `AccountScopeResolver` still
 * honours Place-level grants for a restricted employee, and nothing here reads
 * or widens them: a Place grant confers no submission authority at all.
 *
 * ## Codes identify, they never authorise
 *
 * Every `resolve*` method here takes a public code and returns something only
 * when that code names a record **this user is currently authorised for**. A
 * code naming a real record outside the user's scope returns null, and so does
 * a code naming nothing — the same answer, because any difference between them
 * is an existence oracle. Somebody holding a code they should not have would
 * otherwise learn, from the wording of the refusal, that it belongs to
 * somebody.
 *
 * ## Everything is scoped in the query
 *
 * No method here loads a set and filters it in PHP. A `whereIn` that was
 * supposed to be there and is not is invisible in a diff; a filter that was
 * supposed to run and did not is invisible at runtime until somebody sees data
 * they should not have.
 *
 * ## Authority comes from the platform user, never from Telegram
 *
 * A chat id is a claim, not a credential. Authority is read from the current
 * `user_scope_grants` rows of the linked platform user, on every call — so a
 * revoked assignment takes effect on the next message rather than at the next
 * deploy, and a conversation that started before a revocation cannot finish
 * after it.
 *
 * ## One named exception, decided here and nowhere else
 *
 * `starlink-intake.requests.submit-anywhere` widens where a person who
 * already files requests may file: every active Entity under an active
 * Classification, every active Place with an active assignment to the Entity
 * chosen, every account whose Entity is such a destination. It is read inside the
 * one Entity query every method below goes through, so the keyboard, the
 * codes, the final check and the existing-account match cannot disagree about
 * it — and asked of `PlatformPermissionService` on every call, so a revoked
 * grant ends at the next message like a revoked assignment does. It never
 * makes somebody a requester (`maySubmit()` is asked first and does not read
 * it) and it is not the account view scope: nothing here reads or widens
 * `AccountScopeResolver`.
 */
final readonly class RequestDestinationService
{
    /** Filed inside the requester's own assignment. */
    public const SCOPE_ASSIGNED = 'assigned';

    /** Filed where only `starlink-intake.requests.submit-anywhere` reaches. */
    public const SCOPE_EXPLICIT_ANYWHERE = 'explicit_anywhere';

    public function __construct(
        private EntityPublicCodeService $entityCodes,
        private DistributionPlacePublicCodeService $placeCodes,
        private AccountIdentifierResolver $identifiers,
        private OperatorHierarchyScopeResolver $operatorScope,
        private PlatformPermissionService $permissions,
    ) {}

    // -----------------------------------------------------------------------
    // Entities
    // -----------------------------------------------------------------------

    /**
     * Every active Entity this user may file a request for, right now.
     *
     * Two routes in, and only two:
     *
     * - a **sender** holds one or more `entity_id` grants, and gets exactly
     *   those Entities. Not every Entity in the same classification, and not
     *   anything reachable through their Telegram sender record — an
     *   `intake_senders` row is a chat allow-list entry, not an authorisation.
     * - a **classification supervisor** holds `classification_id` grants, and
     *   gets the active Entities inside them. They submit on behalf of the
     *   branch they supervise.
     *
     * A `distribution_place_id` grant grants no submission authority at all. It
     * is a visibility grant for the accounts screen; letting it select a
     * destination would mean a place-scoped viewer could file against whichever
     * Entity that place happens to belong to.
     *
     * Anyone else — admin included — gets an empty set. Submitting *as* a
     * branch is not an administrative act, and an admin who needs to file one
     * does it from the web with their own identity attached.
     *
     * A requester holding `starlink-intake.requests.submit-anywhere` gets every
     * active Entity under an active Classification instead — see the class
     * note, and `entitiesQuery()`.
     *
     * `$classificationId` is a NARROWING of that set, never a widening: the
     * Classification an Operator chose (`classificationChoicesFor()`). One
     * this person cannot file into gives an empty set rather than being
     * ignored, so a forged id cannot fall back to "all of mine".
     *
     * @return Collection<int,Entity>
     */
    public function authorizedEntitiesFor(User $user, ?int $classificationId = null): Collection
    {
        return $this->entitiesQuery($user, true)
            ?->when($classificationId !== null, fn (Builder $q) => $q->where('classification_id', $classificationId))
            ->orderBy('id')
            ->get() ?? new Collection;
    }

    /**
     * The Classifications an Operator is asked to choose between before a
     * branch, or none when there is nothing to ask.
     *
     * The Classification is normally derived from the branch, and for most
     * people that is all there is to it: a Sender's Telegram profile belongs
     * to one Classification and a Supervisor supervises exactly one. An
     * Operator may serve several, and offering every branch of every one in a
     * single list left nothing establishing which Classification a New
     * Activation was for (owner, 2026-10-21). So an Operator whose filing
     * authority spans more than one is asked first, and the branches offered
     * after that are that Classification's alone.
     *
     * Presentation and narrowing, never authority. The set is the
     * Classifications of `authorizedEntitiesFor()` — the same single statement
     * every other answer here reads, so for an Operator it is their live
     * `intake_operator_party` assignments through
     * `OperatorHierarchyScopeResolver`, active Classifications only, and only
     * those with a branch left to file into. A holder of
     * `starlink-intake.requests.submit-anywhere` is offered every
     * Classification that exception reaches — the authority they hold — with
     * their own assigned ones first; nothing here changes what the exception
     * means, and who may file, the request's `submission_scope`, the trusted
     * own-request rule and the relay are all decided later from the branch, as
     * before.
     *
     * Empty for a Sender and a Supervisor, whatever they hold — their
     * Classification semantics are unchanged (owner, 2026-10-21) — and empty
     * for anyone who files nothing.
     *
     * @return Collection<int,Classification>
     */
    public function classificationChoicesFor(User $user): Collection
    {
        if (in_array($user->role, [User::ROLE_SENDER, User::ROLE_CLASSIFICATION_SUPERVISOR], true)) {
            return new Collection;
        }

        $entities = $this->entitiesQuery($user, true);
        if ($entities === null) {
            return new Collection;
        }

        // Their own first, then any the named exception adds: the question is
        // asked of the Classifications they serve, and a long list of the
        // estate's others must not push those off the first page.
        $assigned = $this->operatorScope->classificationIdsFor($user);

        return Classification::query()
            ->whereIn('id', $entities->select('entities.classification_id'))
            ->orderBy('id')
            ->get()
            ->sortBy(static fn (Classification $c): int => in_array((int) $c->getKey(), $assigned, true) ? 0 : 1)
            ->values();
    }

    /**
     * Whether this Entity is inside the scope this person holds by their own
     * assignment — the scope above WITHOUT the submit-anywhere exception.
     *
     * The question a trusted initiator's own request asks before it settles
     * without a Supervisor (`TrustedOwnRequestPolicy`): a Supervisor has nobody
     * above them only inside the Classification they supervise, and an
     * Operator is trusted only inside the Classifications they serve. Filing
     * somewhere else by the named exception carries no such trust.
     */
    public function isAssignedEntityFor(User $user, int $entityId): bool
    {
        return $this->entitiesQuery($user, false)?->whereKey($entityId)->exists() ?? false;
    }

    /**
     * What authorised this person to file for this Entity, for the request's
     * audit row: their own assignment, or the named exception alone. Answers
     * the later question "why could this Sender file into a Classification
     * they were not assigned to?". Reporting only — it grants nothing.
     */
    public function submissionScopeFor(User $user, int $entityId): string
    {
        return $this->isAssignedEntityFor($user, $entityId) ? self::SCOPE_ASSIGNED : self::SCOPE_EXPLICIT_ANYWHERE;
    }

    /**
     * The Entities this user may file for, as one query, or null for nobody.
     *
     * Every method in this service asks this, so there is one answer: the list
     * offered, the code typed, the Place's parent, the final check and the
     * existing-account match all read the same statement.
     *
     * `$withExplicitScope` false is the person's own assignment only — the
     * scope `isAssignedEntityFor()` reports. Only that method passes it.
     */
    private function entitiesQuery(User $user, bool $withExplicitScope): ?Builder
    {
        if (! $this->maySubmit($user)) {
            return null;
        }

        $query = Entity::query()
            ->where('is_active', true)
            // The parent has to be usable too. An Entity under a deactivated
            // classification is not a place anybody may file into, and its own
            // flag says nothing about its parent's.
            ->whereHas('classification', fn (Builder $q) => $q->where('is_active', true));

        /*
         * The named exception: every active Entity under an active
         * Classification, whatever the person's own grants or assignments say.
         *
         * After `maySubmit()`, never instead of it — it widens where an
         * existing requester may file and makes nobody a requester. Asked of
         * `PlatformPermissionService`, which owns the precedence (a disabled
         * person, `billing`, a role that somehow carries it: all refused), on
         * every call and never remembered by a conversation.
         */
        if ($withExplicitScope && $this->permissions->allows($user, PlatformPermissionService::INTAKE_REQUESTS_SUBMIT_ANYWHERE)) {
            return $query;
        }

        if ($user->role === User::ROLE_SENDER) {
            $classificationId = IntakeSender::query()
                ->where('user_id', $user->getKey())
                ->where('is_active', true)
                ->value('classification_id');

            return $query
                ->whereIn('id', $this->grantColumn($user, 'entity_id'))
                // A Telegram Sender profile is Classification-bound. Grants in
                // another Classification remain administratively visible but
                // are never offered in this profile's confidential code menu.
                ->when($classificationId !== null, fn (Builder $q) => $q->where('classification_id', $classificationId));
        }

        if ($user->role !== User::ROLE_CLASSIFICATION_SUPERVISOR) {
            if ($this->activeOperator($user) === null) {
                return null;
            }

            /*
             * Every branch inside every Classification they hold — which is
             * more than one whenever an operator covers more than one, and has
             * been since the pivot existed.
             *
             * A subquery rather than an id array, so the assignment set is read
             * in the same statement as the Entities it bounds: there is no
             * window in which a Classification is revoked between reading the
             * grants and reading the rows.
             */
            $held = $this->operatorScope->activeClassificationIdsQuery($user);
            if ($held === null) {
                return null;
            }

            return $query->whereIn('classification_id', $held);
        }

        /*
         * A supervisor is exactly one Classification, and more than one fails
         * closed.
         *
         * This used to `whereIn` across every classification grant they held,
         * which quietly did the opposite of the rule: a supervisor whose
         * assignment contradicted itself got the entities of *both* branches
         * rather than none. Caught by a test written for the engineer's ruling,
         * not by reading — the query looked correct and its behaviour on the
         * one input that matters was inverted.
         *
         * Counted rather than delegated to `UserAssignmentService::problemsFor()`.
         * That method now requires *every* assigned target to be usable, which
         * is the right rule for the readiness verifier and the wrong one here:
         * it would stop a sender with five branches from filing because one of
         * them was deactivated, when the bot should simply not offer that one.
         */
        $classificationIds = $this->grantColumn($user, 'classification_id')->pluck('classification_id');
        if ($classificationIds->count() !== 1) {
            return null;
        }

        return $query->where('classification_id', $classificationIds->first());
    }

    /** The one authorised Entity with this id, re-asked of the database now. */
    private function authorizedEntity(User $user, int $entityId): ?Entity
    {
        return $this->entitiesQuery($user, true)?->whereKey($entityId)->first();
    }

    /**
     * The Entity a public code names, when this user may file for it.
     *
     * Null for an unknown code, a malformed one, and one naming an Entity
     * outside the user's current authority. The same null on purpose.
     */
    public function resolveEntityCodeFor(User $user, ?string $code): ?Entity
    {
        $entity = $this->entityCodes->resolve($code);
        if ($entity === null) {
            return null;
        }

        // Re-asked as a scoped query rather than compared against the set
        // above: the authority is whatever the database says now, and this is
        // the cheapest way to be sure the answer is not a stale collection.
        return $this->authorizedEntity($user, (int) $entity->getKey());
    }

    // -----------------------------------------------------------------------
    // Places, inside a chosen Entity
    // -----------------------------------------------------------------------

    /**
     * Every active Place the given Entity may currently use.
     *
     * Read from `entity_distribution_place_assignments`, never from
     * `distribution_places.entity_id`. The column records where a Place came
     * from; the assignment table records where it may be used, and only the
     * second is the question.
     *
     * Both halves must be active: a live relationship pointing at a
     * deactivated Place is not selectable, and neither is a deactivated
     * relationship pointing at a live Place.
     *
     * Returns an empty set when the Entity is not one this user may file for,
     * so a caller that forgets to check the Entity first still cannot widen
     * anything.
     *
     * @return Collection<int,DistributionPlace>
     */
    public function authorizedPlacesFor(User $user, Entity $entity): Collection
    {
        if ($this->authorizedEntity($user, (int) $entity->getKey()) === null) {
            return new Collection;
        }

        return $this->usablePlacesQuery((int) $entity->getKey())->orderBy('id')->get();
    }

    /**
     * This Place, while it is still a live pair with this Entity — an estate
     * fact, not authority.
     *
     * For a Place somebody did not choose just now: the one an account row
     * carries, the one a stored request or activation job recorded. A Place is
     * optional metadata (owner, 2026-10-20), so the caller files or writes
     * with null when this answers null — never with a pair that stopped being
     * one. Who may act on the Entity is asked separately, of the Entity.
     *
     * The same definition `authorizedPlacesFor()` offers from, so a Place is
     * never usable here and unoffered there.
     */
    public function usablePlaceOf(?int $entityId, ?int $placeId): ?DistributionPlace
    {
        if ($entityId === null || $placeId === null) {
            return null;
        }

        return $this->usablePlacesQuery($entityId)->whereKey($placeId)->first();
    }

    /**
     * Active Places with an active assignment to this Entity — read from
     * `entity_distribution_place_assignments`, never from
     * `distribution_places.entity_id` (see `authorizedPlacesFor()`).
     *
     * @return Builder<DistributionPlace>
     */
    private function usablePlacesQuery(int $entityId): Builder
    {
        return DistributionPlace::query()
            ->where('is_active', true)
            ->whereExists(function ($q) use ($entityId): void {
                $q->selectRaw('1')
                    ->from('entity_distribution_place_assignments as epa')
                    ->whereColumn('epa.distribution_place_id', 'distribution_places.id')
                    ->where('epa.entity_id', $entityId)
                    ->where('epa.is_active', true);
            });
    }

    /**
     * The Place a public code names, inside this Entity, for this user.
     *
     * The Entity is a required argument and not an optional hint. A code that
     * names a real Place linked to some *other* Entity the same user is also
     * assigned to still returns null here — the selected Entity is the context,
     * and "it is one of mine" is not the question being asked.
     */
    public function resolvePlaceCodeFor(User $user, Entity $entity, ?string $code): ?DistributionPlace
    {
        $place = $this->placeCodes->resolve($code);
        if ($place === null) {
            return null;
        }

        return $this->authorizedPlacesFor($user, $entity)
            ->firstWhere('id', $place->getKey());
    }

    // -----------------------------------------------------------------------
    // The whole destination
    // -----------------------------------------------------------------------

    /**
     * The destination when there is only one it could be.
     *
     * Returns a destination when the user has exactly one Entity **and** that
     * Entity offers at most one Place: the pair when it has exactly one, the
     * Entity alone when it has none — an Entity with no Place is a destination,
     * not a dead end. Null the moment either has a choice in it — choosing on
     * somebody's behalf when there is a real decision to make is how a request
     * ends up filed against the wrong branch.
     *
     * Null also when there are no Entities. "Nothing to choose from" and "one
     * obvious answer" are different situations and the caller has to tell them
     * apart, which is why the caller asks `authorizedEntitiesFor()` to find out
     * which.
     */
    public function resolveSingleDestinationWhenUnambiguous(User $user): ?RequestDestination
    {
        $entities = $this->authorizedEntitiesFor($user);
        if ($entities->count() !== 1) {
            return null;
        }

        $entity = $entities->first();
        $places = $this->authorizedPlacesFor($user, $entity);
        if ($places->count() > 1) {
            return null;
        }

        return $this->authorizeFinalDestination($user, $entity, $places->first());
    }

    /**
     * The last check, run again immediately before anything is written.
     *
     * Everything it asks has been asked earlier in the conversation, and that
     * is the point: a Telegram exchange spans minutes, and an assignment can be
     * revoked, an Entity deactivated or a relationship switched off inside that
     * window. A flow that trusted its own earlier answer would file the request
     * under authority the user no longer has.
     *
     * Returns null rather than throwing, and null means "refuse, generically".
     * The caller must not report which of the checks failed — the difference
     * between "your assignment was revoked" and "that place was deactivated"
     * is information about the estate.
     *
     * ## The Entity decides; a named Place is only checked
     *
     * The authority is the Entity. `$place` is optional: null files against the
     * Entity alone, which is a complete destination (owner, 2026-10-20). A Place
     * that IS named must be actively assigned to this Entity, or the whole
     * destination is refused — optional never means an invalid pair is
     * accepted, and a Place can neither widen the Entity's scope nor move a
     * request to another Entity. A caller holding a Place it did not choose
     * (an account's own, a stored request's) decides whether to name it; this
     * method never drops one it was given.
     */
    public function authorizeFinalDestination(User $user, Entity $entity, ?DistributionPlace $place = null): ?RequestDestination
    {
        if (! $this->maySubmit($user)) {
            return null;
        }

        $authorizedEntity = $this->authorizedEntity($user, (int) $entity->getKey());
        if ($authorizedEntity === null) {
            return null;
        }

        $authorizedPlace = null;
        if ($place !== null) {
            $authorizedPlace = $this->authorizedPlacesFor($user, $authorizedEntity)
                ->firstWhere('id', $place->getKey());
            if ($authorizedPlace === null) {
                return null;
            }
        }

        $classification = $authorizedEntity->classification;
        if ($classification === null || ! $classification->is_active) {
            return null;
        }

        return new RequestDestination(
            user: $user,
            classification: $classification,
            entity: $authorizedEntity,
            place: $authorizedPlace,
        );
    }

    /**
     * The destination an existing account already has, authorised for this user.
     *
     * This is the counterpart of `authorizeFinalDestination()` for requests
     * about an account that exists. Nothing is chosen: the account was placed
     * somewhere when it was activated, and its row holds where. The operator
     * supplies a number and the number decides the destination.
     *
     * ## Why these requests do not route
     *
     * The routing wizard exists for a new activation, where nothing yet says
     * where the request should go and the operator has to say. An existing
     * account has already answered that question, and asking again would let it
     * be answered differently — a stop filed against a branch the account does
     * not belong to.
     *
     * It also removes the ambiguity a shared Place creates. That ambiguity is
     * real when a Place is all you have; it does not exist here, because the
     * account stores its own Entity alongside its Place.
     *
     * ## What is still checked, and it is the same check
     *
     * The destination read off the account goes through
     * `authorizeFinalDestination()` — the same method the routed flows end at.
     * So a sender still has to hold the account's Entity, and a supervisor
     * still has to be the supervisor of its Classification. Not routing does
     * not mean not authorising; it means the answer is looked up instead of
     * asked for.
     *
     * ## The account's Place does not decide (owner, 2026-10-20)
     *
     * It used to: an account with no Place was refused as having no
     * destination, and one whose Place had been deactivated or unassigned from
     * its Entity was refused as `PLACE_NOT_SELECTABLE` — and the requester was
     * told, in the one sentence every refusal shares, that the device was not
     * among the branches they may use. It was theirs. Now the Entity alone
     * decides. The account's Place travels with the request only while it is
     * actively assigned to the account's Entity; absent, or retired, the
     * request is filed against the Entity with no Place. A retired Place is
     * left off rather than copied — an invalid pair is never written onto a
     * request — and the account row is not touched: it keeps what it holds,
     * and the resolution carries `PLACE_NOT_SELECTABLE` as a note for the log
     * and the audit trail.
     *
     * ## Failing closed
     *
     * The identifier may be any of the five the estate stores — account
     * number, Serial, UT, KIT, ACC — resolved by `AccountIdentifierResolver`
     * inside this actor's submission scope. Per-column duplicates are
     * impossible (unique indexes); a cross-column collision between two
     * distinct in-scope accounts refuses rather than picks a row.
     *
     * Every refusal returns null. Unknown identifier, another branch's
     * account, an account with no Entity and a collision all look identical to
     * the caller, because a caller that can tell them apart can walk the
     * identifier space from one valid account.
     */
    public function authorizeExistingAccount(User $user, string $identifier): ?AccountRequestTarget
    {
        return $this->resolveExistingAccount($user, $identifier)->target;
    }

    /**
     * The same decision, plus a machine-readable reason for the server side.
     *
     * `authorizeExistingAccount()` above is this method with the reason thrown
     * away, and it is written that way on purpose: two implementations of "may
     * this actor file against this account" would eventually disagree, and the
     * one that disagreed permissively would be a hole.
     *
     * The reason exists because a production refusal was undiagnosable. Four
     * distinct causes produce one deliberate sentence to the caller, which is
     * correct for the caller and useless for the engineer reading the incident.
     * It goes to the log and the audit trail, never to Telegram.
     *
     * Note the ordering: the authoritative answer still comes from
     * `authorizeFinalDestination()`. The two probes after it exist only to say
     * *which* half of it refused, and they cannot grant anything — a wrong
     * reason makes a refusal harder to explain, never easier to obtain.
     */
    public function resolveExistingAccount(User $user, string $identifier): ExistingAccountResolution
    {
        if (trim($identifier) === '') {
            return ExistingAccountResolution::refused(ExistingAccountResolution::NUMBER_BLANK);
        }

        // Ahead of matching because the match is scoped to this actor's
        // submission authority — a non-submitter has no scope to match inside.
        // Log-only reordering: the customer copy is one collapsed sentence
        // for every refusal on this path.
        if (! $this->maySubmit($user)) {
            return ExistingAccountResolution::refused(ExistingAccountResolution::ACTOR_MAY_NOT_SUBMIT);
        }

        /*
         * Scope BEFORE match, with the submission authority.
         *
         * The base query is bounded to the entities this actor may file for —
         * `entitiesQuery()`, the same single statement the entity keyboard,
         * the readiness verifier and `authorizeFinalDestination()` read,
         * covering senders, supervisors, operators and the submit-anywhere
         * exception alike. Rows outside it participate in neither matching
         * nor ambiguity, so a foreign row that happens to share a spelling
         * with an in-scope identifier can neither be found nor turn a valid
         * lookup into an AMBIGUOUS refusal.
         *
         * Deliberately NOT `AccountScopeResolver`: that is the *view*
         * authority — gated on `starlink-accounts.view` and `user_scope_grants`,
         * neither of which an intake operator holds (their authority is
         * `intake_operators.assignedClassifications`) — and it would resolve
         * every operator to zero rows. Nor does the submit-anywhere exception
         * reach it: filing against an exact identifier anywhere is not seeing
         * the accounts there.
         */
        $entities = $this->entitiesQuery($user, true);
        if ($entities === null) {
            // A requester with nowhere to file — a Supervisor whose assignment
            // contradicts itself, an Operator with no live Classification —
            // has nothing in scope to match: the same miss as an unknown one.
            return ExistingAccountResolution::refused($this->missReasonFor($identifier));
        }
        $resolution = $this->identifiers->resolve(
            StarlinkAccount::query()->whereIn('entity_id', $entities->select('entities.id')),
            $identifier,
        );

        if ($resolution->outcome === AccountIdentifierResolution::AMBIGUOUS) {
            // Two DISTINCT in-scope accounts wear this string on different
            // identifier columns. Fail closed — picking one would file a
            // request against a device nobody named.
            return ExistingAccountResolution::refused(ExistingAccountResolution::AMBIGUOUS);
        }
        if (! $resolution->isMatched()) {
            return ExistingAccountResolution::refused($this->missReasonFor($identifier));
        }

        /** @var StarlinkAccount $account */
        $account = $resolution->account;

        // Read explicitly off the row. The Entity is never inferred from the
        // Place — that inference is exactly what a shared Place makes wrong,
        // and the account is under no obligation to be the only one at its
        // Place. entity_id is non-null by construction of the scoped match.
        $classificationId = $account->classification_id;

        if ($classificationId === null) {
            // Classification → Entity is the mandatory hierarchy. A row
            // missing its Classification cannot be routed to any group.
            return ExistingAccountResolution::refused(ExistingAccountResolution::WITHOUT_DESTINATION);
        }

        $entity = Entity::query()->with('classification')->find($account->entity_id);

        if ($entity === null) {
            return ExistingAccountResolution::refused(ExistingAccountResolution::HIERARCHY_ROW_MISSING);
        }

        // The account's stored Classification has to agree with its Entity's.
        // If they disagree the row is inconsistent, and guessing which one is
        // right is not something a request flow should do.
        if ((int) $entity->classification_id !== (int) $classificationId) {
            return ExistingAccountResolution::refused(ExistingAccountResolution::CLASSIFICATION_INCONSISTENT);
        }

        /*
         * The account's Place, only while it is still a pair with the
         * account's Entity (`usablePlaceOf()`, the one definition of a usable
         * Place). It decides nothing: the Entity check below is the
         * authority, so a Place can never carry this request anywhere the
         * Entity does not. Absent or retired, the request names no Place; see
         * the method note.
         */
        $placeId = $account->distribution_place_id === null ? null : (int) $account->distribution_place_id;
        $place = $this->usablePlaceOf((int) $entity->getKey(), $placeId);

        $destination = $this->authorizeFinalDestination($user, $entity, $place);
        if ($destination !== null) {
            return ExistingAccountResolution::authorized(
                new AccountRequestTarget($account, $destination),
                $resolution->matchedBy,
                $placeId !== null && $place === null ? ExistingAccountResolution::PLACE_NOT_SELECTABLE : null,
            );
        }

        return ExistingAccountResolution::refused($this->refusalReasonFor($user, $entity));
    }

    /**
     * Which reason a scoped miss goes to the log under. Reporting only.
     *
     * The scoped query cannot tell "no such identifier" from "somebody
     * else's" from "in the estate but unplaced" — that blindness is the
     * anti-enumeration property, and the customer copy keeps it. The server
     * log still needs the distinction, so the miss is re-asked globally,
     * AFTER the refusal is already decided: the same construction as
     * `refusalReasonFor()` — a wrong answer here makes a refusal harder to
     * explain, never easier to obtain.
     */
    private function missReasonFor(string $identifier): string
    {
        $global = $this->identifiers->resolve(StarlinkAccount::query(), $identifier);

        // An account with no Place is not a miss of its own kind: a Place
        // never decides scope, so it is somebody else's Entity — or none.
        return match (true) {
            $global->outcome === AccountIdentifierResolution::AMBIGUOUS => ExistingAccountResolution::AMBIGUOUS,
            ! $global->isMatched() => ExistingAccountResolution::NOT_FOUND,
            $global->account?->entity_id === null => ExistingAccountResolution::WITHOUT_DESTINATION,
            default => ExistingAccountResolution::ENTITY_OUTSIDE_SCOPE,
        };
    }

    /**
     * Why `authorizeFinalDestination()` said no. Reporting only.
     *
     * Only two answers, both about authority: the actor files nothing at all,
     * or not for this Entity (its grant, its Classification, or either one
     * deactivated). There used to be a third — the account's own Place not
     * selectable inside its Entity — and it is gone with the rule it reported:
     * the destination this method explains was built with only a usable Place
     * or none, so a Place cannot be why it was refused.
     */
    private function refusalReasonFor(User $user, Entity $entity): string
    {
        if (! $this->maySubmit($user)) {
            return ExistingAccountResolution::ACTOR_MAY_NOT_SUBMIT;
        }

        // The Entity itself, or — when it checks out — its Classification is
        // what `authorizeFinalDestination()` rejected. Both are scope.
        return ExistingAccountResolution::ENTITY_OUTSIDE_SCOPE;
    }

    // -----------------------------------------------------------------------
    // Internals
    // -----------------------------------------------------------------------

    /**
     * Whether this user's role may file a request at all.
     *
     * A disabled account may not, whatever it holds — checked here rather than
     * only at the entry point, because this service is also called directly by
     * the web flow and the verifier.
     */
    private function maySubmit(User $user): bool
    {
        if ($user->isDisabled()) {
            return false;
        }

        return in_array($user->role, [User::ROLE_SENDER, User::ROLE_CLASSIFICATION_SUPERVISOR], true)
            || $this->activeOperator($user) !== null;
    }

    /**
     * The operator this user may submit as, or null.
     *
     * Identity comes from `OperatorHierarchyScopeResolver` — the one definition
     * of "active operator" on the platform — and the chat-bound variant is the
     * deliberate choice: this service is the submission authority for both
     * Telegram and the web workspace, and requiring the Telegram binding on
     * both is the behaviour that already shipped. Relaxing it for the web would
     * silently widen who may file.
     *
     * The extra condition is submission-specific and stays here: an operator
     * holding no ACTIVE classification has nowhere to file, and answering
     * "yes, they may submit" would put the refusal several screens later.
     */
    private function activeOperator(User $user): ?IntakeOperator
    {
        $operator = $this->operatorScope->chatBoundOperatorFor($user);

        return $operator !== null && $this->operatorScope->classificationIdsFor($user) !== []
            ? $operator
            : null;
    }

    /**
     * The ids in one column of this user's current grants, as a subquery.
     *
     * Returned as a query rather than an array so the caller's `whereIn` stays
     * a single statement — the set is read at the same instant as the rows it
     * filters, and there is no window in which a grant is revoked between the
     * two queries.
     */
    private function grantColumn(User $user, string $column): Builder
    {
        return UserScopeGrant::query()
            ->select($column)
            ->where('user_id', $user->getKey())
            ->whereNotNull($column);
    }
}
