<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Models\Concerns;

use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Links an intake record to the managed account hierarchy.
 *
 * The `hierarchy*` prefix is historical: it existed to distinguish the account
 * hierarchy from the intake party a record was routed through. Those were
 * consolidated into one classification, so `hierarchyClassification()` and
 * `classification()` now resolve to the same record. The prefix is kept until
 * the contract release so existing callers keep working.
 *
 * Records filed before the hierarchy existed carry nulls here and keep only the
 * free text captured at the time — `hierarchySnapshot()` falls back to it and
 * flags the result as unresolved so callers can label it honestly.
 */
trait HasAccountHierarchy
{
    public function hierarchyClassification(): BelongsTo
    {
        return $this->belongsTo(Classification::class, 'classification_id');
    }

    public function hierarchyEntity(): BelongsTo
    {
        return $this->belongsTo(Entity::class, 'entity_id');
    }

    public function hierarchyPlace(): BelongsTo
    {
        return $this->belongsTo(DistributionPlace::class, 'distribution_place_id');
    }

    /** Eager-load set for list endpoints, so a page costs three extra queries. */
    public static function hierarchyEagerLoad(): array
    {
        return ['hierarchyClassification:id,name', 'hierarchyEntity:id,name', 'hierarchyPlace:id,name'];
    }

    /**
     * Canonical names when the record is linked, historical text otherwise.
     *
     * A record counts as resolved only when every link it has survives — a
     * partial link cannot be presented as the current structure. The
     * Classification and the Entity are always required. The Place is not
     * (owner, 2026-10-20): a record filed with no «الجهة الفرعية» — no Place
     * id and no Place text — is resolved with `distribution_place` null. One
     * whose Place link is gone while its text still names one is the old
     * partial case and falls back to the historical text, exactly as before.
     *
     * @return array{resolved:bool,classification:?string,entity:?string,distribution_place:?string}
     */
    public function hierarchySnapshot(): array
    {
        $legacy = $this->legacyHierarchyText();

        $classification = $this->hierarchyClassification?->name;
        $entity = $this->hierarchyEntity?->name;
        $place = $this->hierarchyPlace?->name;
        $filedWithoutPlace = $this->distribution_place_id === null
            && trim((string) ($legacy['distribution_place'] ?? '')) === '';

        if ($classification === null || $entity === null || ($place === null && ! $filedWithoutPlace)) {
            return ['resolved' => false] + $legacy;
        }

        return [
            'resolved' => true,
            'classification' => $classification,
            'entity' => $entity,
            'distribution_place' => $place,
        ];
    }

    /**
     * The pre-hierarchy text this model kept, used when links are absent.
     *
     * @return array{classification:?string,entity:?string,distribution_place:?string}
     */
    abstract protected function legacyHierarchyText(): array;
}
