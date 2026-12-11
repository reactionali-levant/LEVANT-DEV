<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\Identity;

use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\Entity;
use Illuminate\Database\Eloquent\Collection;
use InvalidArgumentException;

/**
 * The single domain gate for a Sender's complete Entity assignment set.
 *
 * A Sender belongs to one Classification. Multiple Entity grants are valid
 * only when every Entity is active and belongs to that same active
 * Classification. Callers may additionally pin the set to the manager's scope
 * and/or to the Sender's existing canonical Classification.
 */
final class SenderEntityAssignmentValidator
{
    /**
     * @param  array<int,int|string|null>  $rawEntityIds
     * @return array{classification:Classification,entities:Collection<int,Entity>,entity_ids:list<int>}
     */
    public function validate(
        array $rawEntityIds,
        ?int $boundClassificationId = null,
        ?int $expectedClassificationId = null,
        bool $lockForUpdate = false,
    ): array {
        $entityIds = array_values(array_unique(array_map('intval', $rawEntityIds)));
        sort($entityIds, SORT_NUMERIC);

        if ($entityIds === []) {
            throw new InvalidArgumentException('entity_not_found');
        }

        $query = Entity::query()->whereIn('id', $entityIds)->orderBy('id');
        if ($lockForUpdate) {
            $query->lockForUpdate();
        }

        /** @var Collection<int,Entity> $entities */
        $entities = $query->get();
        if ($entities->count() !== count($entityIds)) {
            throw new InvalidArgumentException('entity_not_found');
        }

        $classificationIds = $entities->pluck('classification_id')->map(
            fn ($id): int => (int) $id,
        )->unique()->values();
        if ($classificationIds->count() !== 1) {
            throw new InvalidArgumentException('entities_must_share_classification');
        }

        $classificationId = (int) $classificationIds->first();
        if ($boundClassificationId !== null && $classificationId !== $boundClassificationId) {
            throw new InvalidArgumentException('entity_outside_classification');
        }
        if ($expectedClassificationId !== null && $classificationId !== $expectedClassificationId) {
            throw new InvalidArgumentException('entity_outside_classification');
        }

        $classificationQuery = Classification::query()->whereKey($classificationId);
        if ($lockForUpdate) {
            $classificationQuery->lockForUpdate();
        }
        $classification = $classificationQuery->first();
        if ($classification === null) {
            throw new InvalidArgumentException('classification_not_found');
        }
        if (! $classification->is_active) {
            throw new InvalidArgumentException('classification_inactive');
        }
        if ($entities->contains(fn (Entity $entity): bool => ! $entity->is_active)) {
            throw new InvalidArgumentException('entity_inactive');
        }

        foreach ($entities as $entity) {
            $entity->setRelation('classification', $classification);
        }

        return [
            'classification' => $classification,
            'entities' => $entities->keyBy('id'),
            'entity_ids' => $entityIds,
        ];
    }

    /**
     * Keep the compatibility Entity stable while it remains assigned.
     *
     * @param  array{classification:Classification,entities:Collection<int,Entity>,entity_ids:list<int>}  $set
     */
    public function primaryEntity(array $set, ?int $preferredEntityId = null): Entity
    {
        $primaryId = $preferredEntityId !== null
            && in_array($preferredEntityId, $set['entity_ids'], true)
                ? $preferredEntityId
                : $set['entity_ids'][0];

        return $set['entities']->get($primaryId)
            ?? throw new InvalidArgumentException('entity_not_found');
    }
}
