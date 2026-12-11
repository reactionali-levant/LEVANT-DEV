<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Models;

use App\Models\User;
use App\Modules\Accounts\Models\Concerns\NormalizesName;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property int $entity_id
 * @property string $name
 * @property string $name_normalized
 * @property ?string $code legacy operator-typed label, optional and editable
 * @property ?string $public_code server-issued identifier, stable, never editable
 * @property bool $is_active
 */
final class DistributionPlace extends Model
{
    use NormalizesName;

    /**
     * `public_code` is deliberately absent.
     *
     * It is issued by DistributionPlacePublicCodeService and by nothing else,
     * so leaving it out of the allow-list means no `create()` or `fill()`
     * anywhere — present or future, controller or seeder — can carry a chosen
     * code in from a request. The service writes it through an explicit query,
     * not through mass assignment, so it is unaffected by this list.
     */
    protected $fillable = ['name', 'short_name', 'code'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    /**
     * A new Place is immediately usable by the Entity it was created under.
     *
     * Without this, `entity_distribution_place_assignments` would only ever
     * contain what the migration backfilled: every Place created afterwards
     * would have an `entity_id` and no relationship, and the request flow —
     * which reads the assignment table and not the column — would offer the
     * operator nothing.
     *
     * Put on the model rather than in the one service that happens to create
     * Places today, because a seeder, an import and a future controller all
     * create them too, and "remember to also write the pivot" is exactly the
     * kind of rule that holds until it does not.
     *
     * `firstOrCreate` rather than `create`: the migration may already have
     * written this pair, and a Place restored from a backup must not collide
     * with the unique index.
     */
    protected static function booted(): void
    {
        self::created(function (self $place): void {
            if ($place->entity_id === null) {
                return;
            }

            EntityDistributionPlaceAssignment::query()->firstOrCreate(
                [
                    'entity_id' => (int) $place->entity_id,
                    'distribution_place_id' => (int) $place->getKey(),
                ],
                /*
                 * Mirrors the Place, so one created inactive is not silently
                 * selectable.
                 *
                 * The `?? true` is not a guess. `is_active` has a database
                 * default of true, and a row saved without setting it has a
                 * NULL *attribute* at this point even though the stored value
                 * is true — so casting straight to bool made every Place
                 * created that way arrive with an inactive relationship, and
                 * the request flow offered nothing. Found by the destination
                 * tests going red together.
                 */
                ['is_active' => (bool) ($place->getAttribute('is_active') ?? true)],
            );
        });
    }

    /**
     * The Entity this Place was created under.
     *
     * NOT the only Entity that may use it. A Place may serve several, and the
     * set lives in `entity_distribution_place_assignments`; this column records
     * origin and is kept only until the readers have all moved.
     */
    public function entity(): BelongsTo
    {
        return $this->belongsTo(Entity::class);
    }

    /** Every Entity this Place serves, active or not. */
    public function entityAssignments(): HasMany
    {
        return $this->hasMany(EntityDistributionPlaceAssignment::class, 'distribution_place_id');
    }

    public function accounts(): HasMany
    {
        return $this->hasMany(StarlinkAccount::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }
}
