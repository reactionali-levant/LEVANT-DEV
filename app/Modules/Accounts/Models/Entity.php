<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Models;

use App\Models\User;
use App\Modules\Accounts\Models\Concerns\NormalizesName;
use App\Modules\Accounts\Services\EntityPublicCodeService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property int $classification_id
 * @property string $name
 * @property string $name_normalized
 * @property ?string $public_code server-issued identifier, stable, never editable
 * @property bool $is_active
 */
final class Entity extends Model
{
    use NormalizesName;

    /**
     * `public_code` is deliberately absent, exactly as on DistributionPlace.
     *
     * It is issued once by `EntityPublicCodeService` and never changes. Leaving
     * it out of `$fillable` means no request payload, no import row and no
     * `update()` anywhere can set or alter it — the stability is a property of
     * the model rather than a rule somebody has to remember.
     *
     * `code` above is a different thing: an optional human-entered short name
     * from the import, editable and not guaranteed unguessable. It is never
     * used where an opaque identifier is required.
     */
    protected $fillable = ['name', 'short_name', 'code'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    /**
     * A new Entity gets its public code immediately.
     *
     * An Entity without one cannot be offered in the Telegram request flow —
     * the prompt has nothing else it may show — so an Entity without a code is
     * a broken Entity, and the readiness verifier now says so. Making creation
     * the moment it is issued means the system cannot produce one.
     *
     * On the model rather than in the one service that creates Entities today,
     * for the same reason the Place relationship hook is: a seeder, an import
     * and a future controller create them too, and "remember to also call the
     * code service" is the kind of rule that holds until it does not. It was
     * already not holding — twenty-one existing tests built estates whose
     * Entities had no codes.
     *
     * The service is still the only thing that generates one; this only decides
     * *when* it is asked. Failures propagate: an Entity that could not be given
     * a code must not exist, and inside a transaction it will not.
     */
    protected static function booted(): void
    {
        self::created(function (self $entity): void {
            app(EntityPublicCodeService::class)->assign($entity);
        });
    }

    public function classification(): BelongsTo
    {
        return $this->belongsTo(Classification::class);
    }

    /**
     * The Places this Entity originated.
     *
     * NOT the Places it may use. `distribution_places.entity_id` records where
     * a Place came from; a Place may now serve several Entities, and the set
     * this Entity may actually submit against lives in
     * `entity_distribution_place_assignments`.
     *
     * Kept because live code still reads it during the expand phase, and
     * renamed in the comment rather than in the code so existing callers are
     * not silently repointed at a different set.
     */
    public function distributionPlaces(): HasMany
    {
        return $this->hasMany(DistributionPlace::class);
    }

    /** Every Place this Entity may use, active or not. */
    public function placeAssignments(): HasMany
    {
        return $this->hasMany(EntityDistributionPlaceAssignment::class, 'entity_id');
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
