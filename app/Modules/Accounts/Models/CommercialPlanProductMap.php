<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An identifier-based link from a commercial plan to a provider product, scoped
 * by region, direction and account. Never name-based. The DB and
 * `PlanProviderMappingService` keep provider → plan unambiguous.
 *
 * @property int $id
 * @property int $commercial_plan_id
 * @property int $provider_product_id
 * @property string $region_code
 * @property ?string $service_type
 * @property string $direction
 * @property ?string $account_constraint
 */
final class CommercialPlanProductMap extends Model
{
    public const DIRECTION_PLAN_CHANGE = 'plan_change';

    public const DIRECTION_NEW_ACTIVATION = 'new_activation';

    public const DIRECTION_BOTH = 'both';

    protected $table = 'commercial_plan_provider_map';

    protected $fillable = [
        'commercial_plan_id', 'provider_product_id', 'region_code',
        'service_type', 'direction', 'account_constraint',
    ];

    /** @return BelongsTo<CommercialPlan, self> */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(CommercialPlan::class, 'commercial_plan_id');
    }

    /** @return BelongsTo<ProviderProduct, self> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(ProviderProduct::class, 'provider_product_id');
    }

    /** Does this mapping serve the given operation direction? */
    public function servesDirection(string $direction): bool
    {
        return $this->direction === $direction || $this->direction === self::DIRECTION_BOTH;
    }

    /**
     * The one account-scope form: trimmed, and empty treated as "any account"
     * (null). The write path and the read resolver MUST normalise identically —
     * otherwise ' ACC-1' on read misses a stored 'ACC-1' and silently falls back
     * to the any-account SKU.
     */
    public static function normalizeAccountConstraint(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }
}
