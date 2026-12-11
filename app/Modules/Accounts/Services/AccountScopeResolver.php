<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services;

use App\Models\User;
use App\Modules\Accounts\Enums\AllocationStatus;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\EntityDistributionPlaceAssignment;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Platform\Auth\Services\PlatformPermissionService;
use Illuminate\Database\Eloquent\Builder;

/**
 * The single authority on which unified account rows a user may see.
 *
 * Every read path calls this — the accounts list, exports, bulk actions and the
 * Telegram lookup bot. A second implementation is how a bot ends up returning
 * another entity's accounts, so there is deliberately only one.
 *
 * Fail-closed: a disabled user, or a user with neither view-all nor any grant,
 * resolves to zero rows.
 */
final class AccountScopeResolver
{
    /** @var array<int,ResolvedScope> */
    private array $cache = [];

    public function __construct(
        private readonly PlatformPermissionService $permissions,
        private readonly UserAssignmentService $assignments,
        private readonly AccountScopeModeResolver $modes,
    ) {}

    /**
     * @param  Builder<covariant \Illuminate\Database\Eloquent\Model>  $query
     */
    public function apply(Builder $query, User $user): Builder
    {
        $scope = $this->resolve($user);

        if ($scope->isEmpty()) {
            return $query->whereRaw('0 = 1');
        }

        // Applied before the branch filter and before the see-everything
        // shortcut, so it cannot be skipped by a future reordering. This is the
        // only place the activation-ready pool is hidden — every read path goes
        // through apply(), which is what makes "the supervisor cannot see it"
        // true of the list, the detail, the search, the export and the bot at
        // the same time.
        if ($scope->excludesAvailableInventory) {
            $query->where('allocation_status', '<>', AllocationStatus::Available->value);
        }

        if ($scope->seesEverything) {
            return $query;
        }

        return $query->where(function (Builder $inner) use ($scope): void {
            if ($scope->classificationIds !== []) {
                $inner->orWhereIn('classification_id', $scope->classificationIds);
            }
            if ($scope->entityIds !== []) {
                $inner->orWhereIn('entity_id', $scope->entityIds);
            }
            if ($scope->placeIds !== []) {
                $inner->orWhereIn('distribution_place_id', $scope->placeIds);
            }
            // Exact accounts, qualified: `id` is the one column here that a
            // joined table is certain to have too.
            if ($scope->accountIds !== []) {
                $inner->orWhereIn($inner->qualifyColumn('id'), $scope->accountIds);
            }
        });
    }

    /**
     * Would a row filed at this destination be visible to the user?
     *
     * The same OR as apply(), asked of a destination instead of a stored row,
     * so a write can be refused BEFORE it creates or moves an account its own
     * author could not then open. Exact-account grants are left out on
     * purpose: a destination is a place in the hierarchy, and being allowed to
     * see account 453 is not authority over the branch it sits in. Neither is
     * the activation-pool exclusion asked here — that hides a status, not a
     * destination. OptionalDistributionPlaceTest's parity case holds this to
     * apply() on real rows; change one, change both.
     */
    public function wouldSee(User $user, ?int $classificationId, ?int $entityId, ?int $placeId): bool
    {
        $scope = $this->resolve($user);
        if ($scope->isEmpty()) {
            return false;
        }
        if ($scope->seesEverything) {
            return true;
        }

        return ($classificationId !== null && in_array($classificationId, $scope->classificationIds, true))
            || ($entityId !== null && in_array($entityId, $scope->entityIds, true))
            || ($placeId !== null && in_array($placeId, $scope->placeIds, true));
    }

    /**
     * Entities whose WHOLE estate the user sees: those granted directly and
     * those under a granted Classification.
     *
     * Unlike assignableEntityIds() this never lifts a Place grant to its
     * Entity. Holding one Place of an Entity is not seeing the Entity, so it
     * cannot be what lets somebody file an account at the Entity with no Place,
     * or in a sibling Place — both rows they would then be unable to open.
     *
     * @return list<int>|null null means "no restriction"
     */
    public function entityWideIds(User $user): ?array
    {
        $scope = $this->resolve($user);
        if ($scope->seesEverything) {
            return null;
        }

        $ids = $scope->entityIds;
        if ($scope->classificationIds !== []) {
            $ids = array_merge($ids, Entity::query()
                ->whereIn('classification_id', $scope->classificationIds)
                ->pluck('id')->map(fn ($id): int => (int) $id)->all());
        }

        return array_values(array_unique(array_map('intval', $ids)));
    }

    public function resolve(User $user): ResolvedScope
    {
        if (isset($this->cache[$user->id])) {
            return $this->cache[$user->id];
        }

        if ($user->isDisabled()) {
            return $this->cache[$user->id] = ResolvedScope::empty();
        }

        // No account permission at all means no rows, whatever grants exist.
        // Billing lands here: the permission service refuses it the whole
        // account domain, so a stray scope grant cannot open a single row.
        if (! $this->permissions->allows($user, PlatformPermissionService::ACCOUNTS_VIEW)) {
            return $this->cache[$user->id] = ResolvedScope::empty();
        }

        // A classification supervisor or a sender is scoped by its intake
        // assignment — a supervisor's one Classification, a sender's Entities —
        // as `UserAssignmentService` reads it, and not by any scope mode
        // somebody set on the account. An unusable assignment is an empty
        // scope — never a wider one. Checked BEFORE the mode so an intake
        // identity can never be widened by a platform setting.
        if ($this->assignments->requiresAssignment($user)) {
            return $this->cache[$user->id] = $this->assignmentScope($user);
        }

        // The whole table, because this person's effective scope mode says so
        // — their own setting, or their role's default. No grant row to issue
        // or forget.
        if ($this->modes->isUnrestricted($user)) {
            return $this->cache[$user->id] = ResolvedScope::everything();
        }

        // Restricted: exactly the union of the grants. None means nothing.
        $grants = UserScopeGrant::query()->where('user_id', $user->id)->get();

        $classificationIds = $grants->pluck('classification_id')->filter()->unique()->values()->all();
        $entityIds = $grants->pluck('entity_id')->filter()->unique()->values()->all();
        $placeIds = $grants->pluck('distribution_place_id')->filter()->unique()->values()->all();
        $accountIds = $grants->pluck('starlink_account_id')->filter()->unique()->values()->all();

        return $this->cache[$user->id] = new ResolvedScope(
            seesEverything: false,
            classificationIds: array_map('intval', $classificationIds),
            entityIds: array_map('intval', $entityIds),
            placeIds: array_map('intval', $placeIds),
            accountIds: array_map('intval', $accountIds),
        );
    }

    /**
     * The scope of a role whose visibility comes from its intake assignment.
     *
     * UserAssignmentService decides whether the assignment is usable at all —
     * a supervisor's exactly one Classification row, a sender's one or more
     * Entity rows, every one at the right level and pointing at a live record.
     * Anything else is an empty scope, so a misconfigured supervisor or sender
     * sees nothing rather than everything.
     */
    private function assignmentScope(User $user): ResolvedScope
    {
        $resolved = $this->assignments->scopeFor($user);
        if ($resolved === null) {
            return ResolvedScope::empty();
        }

        return new ResolvedScope(
            seesEverything: false,
            classificationIds: $resolved['classification_ids'],
            entityIds: $resolved['entity_ids'],
            placeIds: [],
            excludesAvailableInventory: true,
        );
    }

    /**
     * Entity ids the user may assign an account to — their directly granted
     * entities plus every entity under a granted classification.
     *
     * Exact-account grants add nothing here, deliberately: being allowed to
     * see account 453 is not being allowed to file other accounts under
     * account 453's Entity.
     *
     * @return list<int>|null null means "no restriction"
     */
    public function assignableEntityIds(User $user): ?array
    {
        $scope = $this->resolve($user);
        if ($scope->seesEverything) {
            return null;
        }

        $ids = $scope->entityIds;
        if ($scope->classificationIds !== []) {
            $ids = array_merge($ids, Entity::query()
                ->whereIn('classification_id', $scope->classificationIds)
                ->pluck('id')->map(fn ($id): int => (int) $id)->all());
        }
        if ($scope->placeIds !== []) {
            /*
             * Origin, deliberately, and the one place in this class that still
             * reads the legacy column.
             *
             * This maps UPWARD — a place grant to the Entities its holder may
             * file under — and a shared Place is assigned to several Entities,
             * so resolving it through the assignments table would hand a
             * place-scoped user every Entity that Place serves. That is a wider
             * grant than anybody issued, and widening a grant is not what a
             * cardinality fix is for. `assignablePlaceIds()` below maps downward
             * from an Entity grant, where the assignments table narrows nothing
             * and adds nothing outside the Entity's own links; that one is
             * fixed.
             *
             * If this should follow the assignments too, it is a scope decision
             * with its own review, not a consequence of this one.
             */
            $ids = array_merge($ids, DistributionPlace::query()
                ->whereIn('id', $scope->placeIds)
                ->pluck('entity_id')->map(fn ($id): int => (int) $id)->all());
        }

        return array_values(array_unique($ids));
    }

    /**
     * Distribution places the user may assign an account to.
     *
     * @return list<int>|null null means "no restriction"
     */
    public function assignablePlaceIds(User $user): ?array
    {
        $scope = $this->resolve($user);
        if ($scope->seesEverything) {
            return null;
        }

        /*
         * Downward from the Entities the user sees WHOLE, not from every Entity
         * they may pick. assignableEntityIds() lifts a Place grant to that
         * Place's Entity so the picker can reach the Place at all; expanding
         * from that lifted Entity offered its sibling Places too, and the
         * server then filed accounts there that their author could not open.
         * A Place-scoped user is offered their own Places and nothing else.
         */
        $entityIds = $this->entityWideIds($user) ?? [];
        $ids = $scope->placeIds;
        if ($entityIds !== []) {
            /*
             * The Places an Entity actually serves, which is the assignments
             * table — not the Places that happen to have been created under it.
             *
             * A grant inherits downward, so an Entity grant carries that
             * Entity's Places; the question is only which Places those are, and
             * `distribution_places.entity_id` answers a different one. Reading
             * the column here filtered the dropdown a SECOND time after the
             * endpoint had already been corrected, so a shared Place stayed
             * invisible to precisely the scoped operators most likely to need
             * it, while an admin (unrestricted) saw it.
             *
             * Nothing outside the Entity's own active assignments is added, and
             * place-level grants are untouched.
             */
            $ids = array_merge($ids, EntityDistributionPlaceAssignment::query()
                ->whereIn('entity_id', $entityIds)
                ->where('is_active', true)
                ->pluck('distribution_place_id')->map(fn ($id): int => (int) $id)->all());
        }

        return array_values(array_unique($ids));
    }

    /**
     * Classifications the user may assign an account to.
     *
     * @return list<int>|null null means "no restriction"
     */
    public function assignableClassificationIds(User $user): ?array
    {
        $scope = $this->resolve($user);
        if ($scope->seesEverything) {
            return null;
        }

        $ids = $scope->classificationIds;
        $entityIds = $scope->entityIds;
        if ($scope->placeIds !== []) {
            $entityIds = array_merge($entityIds, DistributionPlace::query()
                ->whereIn('id', $scope->placeIds)
                ->pluck('entity_id')->map(fn ($id): int => (int) $id)->all());
        }
        if ($entityIds !== []) {
            $ids = array_merge($ids, Entity::query()
                ->whereIn('id', $entityIds)
                ->pluck('classification_id')->map(fn ($id): int => (int) $id)->all());
        }

        return array_values(array_unique($ids));
    }

    public function forget(User $user): void
    {
        unset($this->cache[$user->id]);
    }
}
