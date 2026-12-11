<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services;

use App\Models\User;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\EntityDistributionPlaceAssignment;
use App\Platform\Audit\AuditLogger;
use App\Platform\Auth\Services\PlatformPermissionService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Which Distribution Places an Entity may use.
 *
 * The management side of the many-to-many. One Place may serve several
 * Entities — a shared depot, a school two branches hand over at — and each of
 * those relationships is switched on and off independently.
 *
 * ## Retiring a relationship is not deleting anything
 *
 * `deactivate()` leaves the row, the Place and the Entity all in place. That
 * matters twice over: requests already filed against the pair still name it and
 * their history has to stay readable, and the *other* Entities using the same
 * Place are untouched. An administrator ending one branch's use of a shared
 * depot must not remove the depot.
 *
 * There is no delete here at all, and that is deliberate rather than
 * unfinished. A relationship a request was filed against is evidence; a
 * relationship nobody ever used costs one row.
 */
final readonly class EntityPlaceAssignmentService
{
    private const MODULE = 'accounts';

    public const ERR_ENTITY_NOT_FOUND = 'entity_not_found';

    public const ERR_PLACE_NOT_FOUND = 'distribution_place_not_found';

    public const ERR_ALREADY_LINKED = 'relationship_already_exists';

    public const ERR_NOT_LINKED = 'relationship_not_found';

    public const ERR_CROSS_CLASSIFICATION = 'relationship_crosses_classification';

    public const ERR_PERMISSION_DENIED = 'permission_denied';

    public function __construct(
        private AuditLogger $audit,
        private PlatformPermissionService $permissions,
        private UserAssignmentService $assignments,
    ) {}

    /**
     * Link a Place to an Entity, or reactivate a link that was retired.
     *
     * Reactivation rather than a second row: the pair is unique, and a retired
     * relationship coming back is the same relationship. Creating a new one
     * would leave two rows describing the same fact with no reader able to say
     * which is true.
     *
     * @throws InvalidArgumentException
     */
    public function link(User $actor, int $entityId, int $placeId): EntityDistributionPlaceAssignment
    {
        return DB::transaction(function () use ($actor, $entityId, $placeId): EntityDistributionPlaceAssignment {
            $entity = Entity::query()->with('classification')->lockForUpdate()->find($entityId);
            if ($entity === null) {
                throw new InvalidArgumentException(self::ERR_ENTITY_NOT_FOUND);
            }

            $global = $this->assertMayManage($actor, $entity);

            $place = DistributionPlace::query()->with('entity')->lockForUpdate()->find($placeId);
            if ($place === null) {
                throw new InvalidArgumentException(self::ERR_PLACE_NOT_FOUND);
            }

            // Retired Places are not shareable. Linking to one would produce a
            // relationship the routing service filters out anyway, so the link
            // would appear to work and change nothing.
            if (! $place->is_active) {
                throw new InvalidArgumentException(self::ERR_PLACE_NOT_FOUND);
            }

            /*
             * Crossing a Classification is a permission, not a prohibition.
             *
             * It used to be refused outright, on the reasoning that a shared
             * Place across companies would let one company's sender route to
             * another's location. That reasoning describes a *scoped* manager,
             * who administers one branch and has no standing to decide anything
             * about another. It does not describe the global place manager,
             * whose whole job is the estate — and two companies handing over at
             * one depot is a real arrangement somebody has to be able to record.
             *
             * So the rule follows the authority: global may cross, scoped may
             * not. `assertMayManage()` above has already confined a scoped
             * manager to the Entity's own Classification; this confines the
             * Place to the same one, which together means a scoped manager can
             * only ever link within their branch.
             */
            if (! $global && self::crossesOrigin($place, (int) $entity->classification_id)) {
                throw new InvalidArgumentException(self::ERR_CROSS_CLASSIFICATION);
            }

            $existing = EntityDistributionPlaceAssignment::query()
                ->where('entity_id', $entity->getKey())
                ->where('distribution_place_id', $place->getKey())
                ->lockForUpdate()
                ->first();

            if ($existing !== null && $existing->is_active) {
                throw new InvalidArgumentException(self::ERR_ALREADY_LINKED);
            }

            if ($existing !== null) {
                $existing->forceFill(['is_active' => true])->save();
                $this->record($actor, 'entity_place.reactivated', $existing);

                return $existing->fresh();
            }

            $assignment = new EntityDistributionPlaceAssignment;
            $assignment->forceFill([
                'entity_id' => $entity->getKey(),
                'distribution_place_id' => $place->getKey(),
                'is_active' => true,
                'created_by_user_id' => $actor->getKey(),
            ])->save();

            $this->record($actor, 'entity_place.linked', $assignment);

            return $assignment;
        }, 3);
    }

    /**
     * Retire a relationship. Nothing is deleted.
     *
     * Takes effect immediately: the routing service reads `is_active` on every
     * request, so a sender part-way through a conversation is refused at the
     * next step rather than at the next deploy.
     *
     * @throws InvalidArgumentException
     */
    public function deactivate(User $actor, int $entityId, int $placeId): EntityDistributionPlaceAssignment
    {
        return DB::transaction(function () use ($actor, $entityId, $placeId): EntityDistributionPlaceAssignment {
            $entity = Entity::query()->lockForUpdate()->find($entityId);
            if ($entity === null) {
                throw new InvalidArgumentException(self::ERR_ENTITY_NOT_FOUND);
            }

            $this->assertMayManage($actor, $entity);

            $assignment = EntityDistributionPlaceAssignment::query()
                ->where('entity_id', $entityId)
                ->where('distribution_place_id', $placeId)
                ->lockForUpdate()
                ->first();

            if ($assignment === null) {
                throw new InvalidArgumentException(self::ERR_NOT_LINKED);
            }

            $assignment->forceFill(['is_active' => false])->save();
            $this->record($actor, 'entity_place.retired', $assignment);

            return $assignment->fresh();
        }, 3);
    }

    /**
     * Every Entity a Place currently serves, for the management screen.
     *
     * Includes retired relationships — an administrator deciding whether to
     * bring one back needs to see that it exists.
     *
     * @return Collection<int,EntityDistributionPlaceAssignment>
     */
    public function entitiesUsing(int $placeId): Collection
    {
        return EntityDistributionPlaceAssignment::query()
            ->with('entity')
            ->where('distribution_place_id', $placeId)
            ->orderBy('entity_id')
            ->get();
    }

    /**
     * Every Place an Entity may use, for the management screen.
     *
     * @return Collection<int,EntityDistributionPlaceAssignment>
     */
    public function placesFor(int $entityId): Collection
    {
        return EntityDistributionPlaceAssignment::query()
            ->with('distributionPlace')
            ->where('entity_id', $entityId)
            ->orderBy('distribution_place_id')
            ->get();
    }

    /**
     * May this actor decide which Places an Entity uses, and how far?
     *
     * Here rather than only in the controller, because the controller is not
     * the only caller — a console command, a future importer or a test can
     * reach the service directly, and a rule that lives one layer above the
     * write is a rule the next caller does not know about.
     *
     * A scoped manager is confined to its own branch. Its branch comes from its
     * own assignment and never from an argument: an assignment that is missing,
     * duplicated or broken resolves to null and is refused, so a scoped actor
     * with a bad assignment can do nothing rather than anything.
     *
     * @return bool true for a global manager, who may also link across
     *              Classifications; false for a scoped one, who may not.
     *
     * @throws InvalidArgumentException
     */
    private function assertMayManage(User $actor, Entity $entity): bool
    {
        if ($this->permissions->allows($actor, PlatformPermissionService::MASTER_DATA_PLACES_MANAGE)) {
            return true;
        }

        /*
         * The narrow reference-data key may link, and is NOT global.
         *
         * Returning false is the point: `link()` uses the flag to decide
         * whether a Place from ANOTHER Classification may be attached, and that
         * is a decision about the estate which this key does not confer. The
         * workbook workflow links a Place it found inside the row's
         * Classification — which may be through a link to a Place created in
         * another — and asks `mayLinkAcrossOrigin()` before it plans one, so a
         * holder is refused in the preview rather than by
         * `relationship_crosses_classification` here.
         *
         * Placed before the own-classification check because that one requires
         * a supervisor ASSIGNMENT, which a Data Entry operator does not have.
         */
        if ($this->permissions->allows($actor, PlatformPermissionService::MASTER_DATA_REFERENCE_CREATE)) {
            return false;
        }

        if (! $this->permissions->allows($actor, PlatformPermissionService::MASTER_DATA_PLACES_MANAGE_OWN)) {
            throw new InvalidArgumentException(self::ERR_PERMISSION_DENIED);
        }

        $bound = $this->assignments->classificationIdFor($actor);
        if ($bound === null || $bound !== (int) $entity->classification_id) {
            throw new InvalidArgumentException(self::ERR_PERMISSION_DENIED);
        }

        return false;
    }

    /**
     * Whether this actor may link a Place from another Classification.
     *
     * Public so the picker can ask the same question the write asks. The
     * options a screen offers and the links the service accepts have to be the
     * same set: an option that is then refused reads as a bug, and an option
     * withheld from somebody who may in fact use it is a feature they cannot
     * find. Neither is a reason to relax the write — this exists so the *read*
     * can be as strict, and no stricter.
     */
    public function mayCrossClassifications(User $actor): bool
    {
        return $this->permissions->allows($actor, PlatformPermissionService::MASTER_DATA_PLACES_MANAGE);
    }

    /**
     * Whether the Place's origin lets this actor link it to an Entity of this
     * Classification — `link()`'s crossing rule, for a reader that has to
     * promise the same answer before the write is asked.
     *
     * The origin is where the Place was created (`distribution_places.entity_id`),
     * not where it is used now. A depot created in one company that a global
     * manager already shares with a branch of another is found inside the second
     * company through that link, and is still the first company's: only a global
     * place manager may link it to a further branch there. The reference-data
     * preview promised exactly that link to a scoped or narrow-key holder, and
     * the apply refused it (ACC-13).
     *
     * The origin only. Whether the actor may manage the Entity at all is
     * `assertMayManage()`'s, asked by the write and by the caller's own rule.
     */
    public function mayLinkAcrossOrigin(User $actor, DistributionPlace $place, int $classificationId): bool
    {
        return ! self::crossesOrigin($place, $classificationId) || $this->mayCrossClassifications($actor);
    }

    /**
     * The Entities this actor could give this Place — the picker on the Place's
     * own page, which is the same relationship seen from the other end.
     *
     * The set `link()` would accept, asked here so the two cannot drift: a
     * global place manager may offer any active Entity; a scoped one only the
     * Entities of their own Classification, and nothing at all for a Place that
     * came from another Classification, because `link()` refuses that crossing
     * for them. Already related — active or retired — is not a candidate: a
     * retired relationship is brought back from its own row.
     *
     * A courtesy, never the authority: every link re-decides in `link()`.
     *
     * @return Collection<int,Entity>
     */
    public function linkableEntitiesFor(User $actor, DistributionPlace $place): Collection
    {
        if ($actor->isDisabled() || ! $place->is_active) {
            return new Collection;
        }

        $bound = null;
        if (! $this->mayCrossClassifications($actor)) {
            if (! $this->permissions->allows($actor, PlatformPermissionService::MASTER_DATA_PLACES_MANAGE_OWN)) {
                return new Collection;
            }
            $bound = $this->assignments->classificationIdFor($actor);
            if ($bound === null || self::crossesOrigin($place, $bound)) {
                return new Collection;
            }
        }

        return Entity::query()
            ->with('classification:id,name')
            ->where('is_active', true)
            ->when($bound !== null, fn ($query) => $query->where('classification_id', $bound))
            ->whereNotExists(function ($query) use ($place): void {
                $query->selectRaw('1')
                    ->from('entity_distribution_place_assignments as epa')
                    ->whereColumn('epa.entity_id', 'entities.id')
                    ->where('epa.distribution_place_id', $place->getKey());
            })
            ->orderBy('name_normalized')
            ->get(['id', 'name', 'classification_id']);
    }

    /**
     * Was this Place created in another Classification? The one statement of
     * the crossing, read by `link()`, `mayLinkAcrossOrigin()` and the picker.
     * A Place with no origin Entity crosses nothing.
     */
    private static function crossesOrigin(DistributionPlace $place, int $classificationId): bool
    {
        $origin = $place->entity?->classification_id;

        return $origin !== null && (int) $origin !== $classificationId;
    }

    private function record(User $actor, string $action, EntityDistributionPlaceAssignment $assignment): void
    {
        $this->audit->success(self::MODULE, $action, $actor, [
            'entity_distribution_place_assignment_id' => (int) $assignment->getKey(),
            'entity_id' => (int) $assignment->entity_id,
            'distribution_place_id' => (int) $assignment->distribution_place_id,
        ]);
    }
}
