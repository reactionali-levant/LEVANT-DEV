<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One Entity may use one Distribution Place.
 *
 * A first-class model rather than a bare pivot, because the relationship
 * carries state of its own: it can be deactivated without deleting it, and it
 * records who created it. A `belongsToMany` with extra columns would express
 * the same rows and hide exactly the parts that matter.
 *
 * The pair `(entity_id, distribution_place_id)` is the destination of a
 * request. Neither half is sufficient on its own — a Place shared by two
 * Entities cannot say which one a request was for.
 *
 * @property int $id
 * @property int $entity_id
 * @property int $distribution_place_id
 * @property bool $is_active
 * @property int|null $created_by_user_id
 */
final class EntityDistributionPlaceAssignment extends Model
{
    protected $table = 'entity_distribution_place_assignments';

    protected $fillable = [
        'entity_id',
        'distribution_place_id',
        'is_active',
        'created_by_user_id',
    ];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    public function entity(): BelongsTo
    {
        return $this->belongsTo(Entity::class, 'entity_id');
    }

    public function distributionPlace(): BelongsTo
    {
        return $this->belongsTo(DistributionPlace::class, 'distribution_place_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }
}
