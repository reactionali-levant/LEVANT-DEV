<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\SmartImport;

/**
 * The deduplicated set of records and links a confirmed apply would create.
 *
 * Deduplication is the whole point. A 10,000-row file referencing one new entity
 * proposes it 10,000 times; the plan has to hold it once, or the apply step
 * creates ten thousand entities — or, with the unique index doing its job, fails
 * 9,999 times and reports a mess.
 *
 * ## A shared Place is one Place and many links
 *
 * Identity for a Classification or an Entity is the pair (parent, normalised
 * name). For a **Distribution Place it is (Classification, normalised name)**,
 * not (Entity, name) — because a Place may serve many Entities and the live
 * relationship is `entity_distribution_place_assignments`.
 *
 * A workbook naming المركزية for fifty branches of one company therefore plans
 * *one* Place and *fifty* links. Keyed per Entity it planned fifty Places, which
 * is fifty identical-looking records, fifty public codes, and no way afterwards
 * to say which one the requests were filed against. The preview shows it the
 * same way: one Place, with a count of the branches it will serve.
 *
 * A parent that is itself being created has no id yet, so it is keyed by its own
 * proposed name. The apply step walks the plan parent-first and substitutes real
 * ids as it goes.
 */
final class HierarchyPlan
{
    /** @var array<string,array{name:string}> normalised name => plan entry */
    private array $classifications = [];

    /** @var array<string,array{name:string,classification_id:?int,classification_name:?string}> */
    private array $entities = [];

    /** @var array<string,array{name:string,classification_id:?int,classification_name:?string,entities:array<string,array{id:?int,name:?string}>}> */
    private array $places = [];

    /**
     * Links between records that BOTH already exist.
     *
     * The ordinary case for a shared depot gaining another branch: nothing is
     * created, one row in the join table appears. Kept separate from the place
     * entries because it needs no name resolution at all.
     *
     * @var array<string,array{entity_id:int,distribution_place_id:int}>
     */
    private array $assignments = [];

    public function add(HierarchyResolution $resolution): void
    {
        if ($resolution->proposedClassification !== null) {
            $this->classifications[$resolution->proposedClassification] = [
                'name' => $resolution->proposedClassification,
            ];
        }

        $classificationKey = $resolution->classificationId
            ?? ($resolution->proposedClassification === null ? null : 'new:'.$resolution->proposedClassification);

        if ($resolution->proposedEntity !== null) {
            // Keyed by resolved parent id when the classification exists, and by
            // the parent's proposed name when it does not — so an entity under a
            // new classification is distinct from one with the same name under an
            // existing classification.
            $this->entities[$classificationKey."\0".$resolution->proposedEntity] = [
                'name' => $resolution->proposedEntity,
                'classification_id' => $resolution->classificationId,
                'classification_name' => $resolution->proposedClassification,
            ];
        }

        if ($resolution->proposedPlace !== null) {
            $key = $classificationKey."\0".$resolution->proposedPlace;
            $entityKey = $resolution->entityId !== null
                ? (string) $resolution->entityId
                : 'new:'.(string) $resolution->proposedEntity;

            $this->places[$key] ??= [
                'name' => $resolution->proposedPlace,
                'classification_id' => $resolution->classificationId,
                'classification_name' => $resolution->proposedClassification,
                'entities' => [],
            ];
            // Every branch that referenced this Place, collected once each. This
            // is the list the apply turns into assignment rows.
            $this->places[$key]['entities'][$entityKey] = [
                'id' => $resolution->entityId,
                'name' => $resolution->proposedEntity,
            ];
        }

        if ($resolution->needsPlaceAssignment
            && $resolution->entityId !== null
            && $resolution->placeId !== null) {
            $this->assignments[$resolution->entityId."\0".$resolution->placeId] = [
                'entity_id' => $resolution->entityId,
                'distribution_place_id' => $resolution->placeId,
            ];
        }
    }

    /**
     * The plan as it is persisted in the batch summary.
     *
     * Compact on purpose: names and parent references only. No row numbers, no
     * cell values, and it stays small however large the file was, because it is
     * bounded by how much hierarchy is missing rather than by row count.
     *
     * Places carry `entity_count` rather than the branch list, so a depot shared
     * by fifty branches is one line saying fifty rather than fifty lines.
     *
     * @return array{classifications:list<array<string,mixed>>,entities:list<array<string,mixed>>,distribution_places:list<array<string,mixed>>,assignments:int}
     */
    public function toArray(): array
    {
        $places = [];
        foreach ($this->places as $entry) {
            $places[] = [
                'name' => $entry['name'],
                'classification_id' => $entry['classification_id'],
                'classification_name' => $entry['classification_name'],
                'entity_count' => count($entry['entities']),
            ];
        }

        return [
            'classifications' => array_values($this->classifications),
            'entities' => array_values($this->entities),
            'distribution_places' => $places,
            'assignments' => $this->assignmentCount(),
        ];
    }

    /**
     * The place entries with their branch lists, for the apply.
     *
     * Not in `toArray()`: the summary is read by a browser and the branch list
     * grows with the estate, while the count does not.
     *
     * @return list<array{name:string,classification_id:?int,classification_name:?string,entities:list<array{id:?int,name:?string}>}>
     */
    public function placeEntries(): array
    {
        $entries = [];
        foreach ($this->places as $entry) {
            $entries[] = [
                'name' => $entry['name'],
                'classification_id' => $entry['classification_id'],
                'classification_name' => $entry['classification_name'],
                'entities' => array_values($entry['entities']),
            ];
        }

        return $entries;
    }

    /** @return list<array{entity_id:int,distribution_place_id:int}> */
    public function existingAssignments(): array
    {
        return array_values($this->assignments);
    }

    /** Links this plan would add, whether or not the Place is new. */
    private function assignmentCount(): int
    {
        $total = count($this->assignments);
        foreach ($this->places as $entry) {
            $total += count($entry['entities']);
        }

        return $total;
    }

    public function isEmpty(): bool
    {
        return $this->classifications === []
            && $this->entities === []
            && $this->places === []
            && $this->assignments === [];
    }

    public function count(): int
    {
        return count($this->classifications)
            + count($this->entities)
            + count($this->places)
            + count($this->assignments);
    }
}
