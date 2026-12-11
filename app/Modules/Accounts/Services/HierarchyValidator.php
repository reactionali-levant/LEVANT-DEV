<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\EntityDistributionPlaceAssignment;
use InvalidArgumentException;

/**
 * Server-side gatekeeper for hierarchy assignment.
 *
 * The cascading dropdowns in the SPA are a convenience, not a control: a
 * hand-crafted request pairing classification 1 with entity 50 must be rejected
 * here even though the UI would never offer that combination.
 */
final class HierarchyValidator
{
    public function __construct(private readonly AccountScopeResolver $resolver) {}

    /**
     * `$requireEntity` demands a Classification and an Entity. The Place is
     * optional at every level since the owner's 2026-11 ruling: an account may
     * belong to an Entity as a whole. What an empty Place may never do is let
     * somebody whose grant is one Place file an account above it — see
     * assertWithinScope().
     *
     * @param  array{classification_id:?int,entity_id:?int,distribution_place_id:?int}  $ids
     * @return array{classification_id:?int,entity_id:?int,distribution_place_id:?int}
     */
    public function validateAssignment(User $actor, array $ids, bool $requireEntity): array
    {
        $classificationId = $ids['classification_id'] ?? null;
        $entityId = $ids['entity_id'] ?? null;
        $placeId = $ids['distribution_place_id'] ?? null;

        if ($requireEntity && ($classificationId === null || $entityId === null)) {
            throw new InvalidArgumentException('hierarchy_incomplete');
        }
        if ($classificationId === null && ($entityId !== null || $placeId !== null)) {
            throw new InvalidArgumentException('hierarchy_incomplete');
        }
        if ($entityId === null && $placeId !== null) {
            throw new InvalidArgumentException('hierarchy_incomplete');
        }
        if ($classificationId === null) {
            return ['classification_id' => null, 'entity_id' => null, 'distribution_place_id' => null];
        }

        $classification = Classification::query()->find($classificationId);
        if ($classification === null || ! $classification->is_active) {
            throw new InvalidArgumentException('classification_not_found');
        }

        $entity = null;
        if ($entityId !== null) {
            $entity = Entity::query()->find($entityId);
            if ($entity === null || ! $entity->is_active) {
                throw new InvalidArgumentException('entity_not_found');
            }
            if ((int) $entity->classification_id !== (int) $classification->id) {
                throw new InvalidArgumentException('entity_outside_classification');
            }
        }

        if ($placeId !== null) {
            $place = DistributionPlace::query()->find($placeId);
            if ($place === null || ! $place->is_active) {
                throw new InvalidArgumentException('distribution_place_not_found');
            }
            if ($entity === null) {
                throw new InvalidArgumentException('place_outside_entity');
            }
            /*
             * The pair, not the Place's own column.
             *
             * `distribution_places.entity_id` survives from before Places could
             * be shared and now means only "the Entity this Place was created
             * under". A school or depot serving two Entities has one row there
             * and two rows here, so reading the column would refuse the second
             * Entity — a destination the admin screen offers and the intake
             * router already accepts. This class was one of the readers the
             * expand-migrate-contract note in
             * 2026_08_04_000002_create_entity_distribution_place_assignments
             * says must be moved before the column is dropped.
             *
             * The backfill gave every pre-existing Place an active row for its
             * own Entity, so this is strictly wider than the old rule and never
             * narrower — it accepts everything the column accepted, plus the
             * shared links.
             */
            $linked = EntityDistributionPlaceAssignment::query()
                ->where('entity_id', $entity->id)
                ->where('distribution_place_id', $place->id)
                ->where('is_active', true)
                ->exists();
            if (! $linked) {
                throw new InvalidArgumentException('place_outside_entity');
            }
        }

        $this->assertWithinScope($actor, $classification->id, $entityId, $placeId);

        return [
            'classification_id' => (int) $classification->id,
            'entity_id' => $entityId === null ? null : (int) $entityId,
            'distribution_place_id' => $placeId === null ? null : (int) $placeId,
        ];
    }

    private function assertWithinScope(User $actor, int $classificationId, ?int $entityId, ?int $placeId): void
    {
        $allowedClassifications = $this->resolver->assignableClassificationIds($actor);
        if ($allowedClassifications !== null && ! in_array($classificationId, $allowedClassifications, true)) {
            throw new InvalidArgumentException('hierarchy_outside_scope');
        }

        if ($entityId !== null) {
            $allowedEntities = $this->resolver->assignableEntityIds($actor);
            if ($allowedEntities !== null && ! in_array($entityId, $allowedEntities, true)) {
                throw new InvalidArgumentException('hierarchy_outside_scope');
            }
        }

        if ($placeId !== null) {
            $allowedPlaces = $this->resolver->assignablePlaceIds($actor);
            if ($allowedPlaces !== null && ! in_array($placeId, $allowedPlaces, true)) {
                throw new InvalidArgumentException('hierarchy_outside_scope');
            }
        }

        /*
         * The destination must be one its author can open afterwards.
         *
         * The lists above say which levels somebody may PICK, and they lift a
         * Place grant to its Entity and Classification so the cascade can reach
         * the Place at all. Each level passing on its own therefore did not
         * mean the row would be visible: a Place-scoped user could file an
         * account in a sibling Place, and — once the Place became optional —
         * at the Entity with no Place, and lose sight of it the moment it was
         * saved. Neither widens what they read, but an account its own author
         * cannot see is one nobody in that scope can correct. The empty Place
         * gets its own code because the fix is to choose one.
         */
        if (! $this->resolver->wouldSee($actor, $classificationId, $entityId, $placeId)) {
            throw new InvalidArgumentException(
                $placeId === null && $entityId !== null ? 'distribution_place_required' : 'hierarchy_outside_scope',
            );
        }
    }
}
