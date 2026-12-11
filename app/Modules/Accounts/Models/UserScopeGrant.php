<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Exactly one of classification_id / entity_id / distribution_place_id /
 * starlink_account_id is set. The invariant is enforced by ScopeGrantService
 * and, on MySQL, by a CHECK. The account level names one exact account and
 * covers nothing else; the other three inherit downward.
 *
 * @property int $user_id
 * @property int|null $classification_id
 * @property int|null $entity_id
 * @property int|null $distribution_place_id
 * @property int|null $starlink_account_id
 * @property string $scope_key derived; see booted()
 */
final class UserScopeGrant extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['granted_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function classification(): BelongsTo
    {
        return $this->belongsTo(Classification::class);
    }

    public function entity(): BelongsTo
    {
        return $this->belongsTo(Entity::class);
    }

    public function distributionPlace(): BelongsTo
    {
        return $this->belongsTo(DistributionPlace::class);
    }

    public function starlinkAccount(): BelongsTo
    {
        return $this->belongsTo(StarlinkAccount::class);
    }

    public function grantedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'granted_by_user_id');
    }

    /**
     * `scope_key` is maintained here and nowhere else.
     *
     * The column exists so uniqueness can be `(user_id, scope_key)` with no
     * NULL in it — the original four-column index could never fire, because
     * every row carries two NULLs and SQL treats NULLs as distinct.
     *
     * Computed on `saving` rather than left to callers: a row written without
     * it would violate the NOT NULL, and a row written with a *wrong* one would
     * be worse — it would slip past the unique index and reintroduce exactly
     * the duplicate this exists to stop.
     */
    protected static function booted(): void
    {
        self::saving(function (self $grant): void {
            $grant->scope_key = $grant->scopeKey();
        });
    }

    /** `c:12`, `e:34`, `p:56`, `a:78`. */
    public function scopeKey(): string
    {
        return match (true) {
            $this->classification_id !== null => 'c:'.$this->classification_id,
            $this->entity_id !== null => 'e:'.$this->entity_id,
            $this->distribution_place_id !== null => 'p:'.$this->distribution_place_id,
            $this->starlink_account_id !== null => 'a:'.$this->starlink_account_id,
            // Unreachable while the CHECK holds. Reaching it means a row that
            // grants nothing, and failing loudly is better than storing a key
            // that collides with every other empty grant.
            default => throw new \LogicException('scope grant names no hierarchy level'),
        };
    }

    public function level(): string
    {
        return match (true) {
            $this->classification_id !== null => 'classification',
            $this->entity_id !== null => 'entity',
            $this->distribution_place_id !== null => 'distribution_place',
            default => 'account',
        };
    }
}
