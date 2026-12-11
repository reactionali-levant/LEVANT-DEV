<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services;

use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\MasterDataAlias;
use App\Modules\Accounts\ValueObjects\NormalizedName;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Maps imported hierarchy text onto existing master-data records.
 *
 * Matching is exact on the normalised name, plus any alias an operator has
 * previously approved. There is no fuzzy matching on purpose: a near-miss here
 * would silently move accounts into somebody else's access scope.
 *
 * Nothing is ever created. Unmatched values come back as pending names.
 */
final class MasterDataResolver
{
    /** @var array<string,array<string,int>>|null */
    private ?array $index = null;

    /**
     * @return array{
     *   ids: array{classification_id:?int,entity_id:?int,distribution_place_id:?int},
     *   pending_columns: array<string,?string>,
     *   pending: array<string,?array{name:string,hash:string}>,
     *   has_pending: bool
     * }
     */
    public function resolve(?string $classification, ?string $entity, ?string $place): array
    {
        $this->boot();

        $classificationId = $this->lookup('classification', $classification, null);
        $entityId = $this->lookup('entity', $entity, $classificationId);
        $placeId = $this->lookup('distribution_place', $place, $entityId);

        // A child cannot be considered resolved if its parent is not: the same
        // place name can exist under several entities.
        if ($classificationId === null) {
            $entityId = null;
        }
        if ($entityId === null) {
            $placeId = null;
        }

        $pending = [
            'classification' => $classificationId === null ? $this->pending($classification) : null,
            'entity' => $entityId === null ? $this->pending($entity) : null,
            'distribution_place' => $placeId === null ? $this->pending($place) : null,
        ];

        return [
            'ids' => [
                'classification_id' => $classificationId,
                'entity_id' => $entityId,
                'distribution_place_id' => $placeId,
            ],
            'pending_columns' => [
                'pending_classification_name' => $pending['classification']['name'] ?? null,
                'pending_classification_hash' => $pending['classification']['hash'] ?? null,
                'pending_entity_name' => $pending['entity']['name'] ?? null,
                'pending_entity_hash' => $pending['entity']['hash'] ?? null,
                'pending_distribution_place_name' => $pending['distribution_place']['name'] ?? null,
                'pending_distribution_place_hash' => $pending['distribution_place']['hash'] ?? null,
            ],
            'pending' => $pending,
            'has_pending' => $pending['classification'] !== null
                || $pending['entity'] !== null
                || $pending['distribution_place'] !== null,
        ];
    }

    /** @return array{name:string,hash:string}|null */
    private function pending(?string $raw): ?array
    {
        if ($raw === null) {
            return null;
        }
        try {
            $normalized = NormalizedName::from($raw);
        } catch (InvalidArgumentException) {
            return null;
        }
        if ($normalized === null) {
            return null;
        }

        return ['name' => $normalized->value, 'hash' => $normalized->hash];
    }

    private function lookup(string $level, ?string $raw, ?int $parentId): ?int
    {
        if ($raw === null) {
            return null;
        }
        try {
            $normalized = NormalizedName::from($raw);
        } catch (InvalidArgumentException) {
            return null;
        }
        if ($normalized === null) {
            return null;
        }

        $key = $level === 'classification'
            ? $normalized->normalized
            : ($parentId === null ? null : $parentId.'|'.$normalized->normalized);

        if ($key === null) {
            return null;
        }

        return $this->index[$level][$key]
            ?? $this->index['alias_'.$level][$normalized->normalized]
            ?? null;
    }

    private function boot(): void
    {
        if ($this->index !== null) {
            return;
        }

        $index = [
            'classification' => [],
            'entity' => [],
            'distribution_place' => [],
            'alias_classification' => [],
            'alias_entity' => [],
            'alias_distribution_place' => [],
        ];

        foreach (Classification::query()->where('is_active', true)->get(['id', 'name_normalized']) as $row) {
            $index['classification'][$row->name_normalized] = (int) $row->id;
        }
        foreach (Entity::query()->where('is_active', true)->get(['id', 'classification_id', 'name_normalized']) as $row) {
            $index['entity'][$row->classification_id.'|'.$row->name_normalized] = (int) $row->id;
        }
        /*
         * Indexed by every Entity the Place SERVES, not by the one it was
         * created under.
         *
         * A shared Place has one `distribution_places.entity_id` and several
         * active assignment rows. Keying on the column would resolve the name
         * under its originating Entity and report "not found" under the other —
         * for a link the admin screen created deliberately.
         *
         * Ambiguity is left unresolved rather than guessed: if one Entity ends
         * up with two active Places of the same normalized name, no lookup can
         * say which was meant, and picking the lower id would file accounts
         * somewhere nobody chose. It surfaces as an unresolved name, which the
         * caller reports as a pending/unknown Place.
         */
        $places = DB::table('entity_distribution_place_assignments as epa')
            ->join('distribution_places as dp', 'dp.id', '=', 'epa.distribution_place_id')
            ->where('epa.is_active', true)
            ->where('dp.is_active', true)
            ->orderBy('dp.id')
            ->get(['epa.entity_id', 'dp.id', 'dp.name_normalized']);

        $ambiguous = [];
        foreach ($places as $row) {
            $key = $row->entity_id.'|'.$row->name_normalized;
            if (isset($index['distribution_place'][$key])
                && $index['distribution_place'][$key] !== (int) $row->id) {
                $ambiguous[$key] = true;

                continue;
            }
            $index['distribution_place'][$key] = (int) $row->id;
        }
        foreach (array_keys($ambiguous) as $key) {
            unset($index['distribution_place'][$key]);
        }
        foreach (MasterDataAlias::query()->get(['level', 'alias_normalized', 'target_id']) as $row) {
            $index['alias_'.$row->level][$row->alias_normalized] = (int) $row->target_id;
        }

        $this->index = $index;
    }

    /** Forces a reload — used after a mapping is applied mid-session. */
    public function flush(): void
    {
        $this->index = null;
    }
}
