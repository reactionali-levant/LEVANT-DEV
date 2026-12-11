<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Models;

use App\Modules\Accounts\ValueObjects\ProviderDataBlockProducts;
use App\Modules\Accounts\ValueObjects\ProviderPlanValue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One Starlink provider SKU in one region (read-only capture). Kept distinct
 * from the plans LEVANT sells; its `product_type` says whether it is a
 * subscription plan, an access fee, Standby, a data-block plan's base, a
 * recurring data block or a one-time top-up.
 *
 * @property int $id
 * @property string $product_id
 * @property string $region_code
 * @property ?string $currency
 * @property string $product_type
 * @property bool $is_standby
 * @property ?int $data_allowance_gb
 * @property bool $is_unlimited
 * @property int|null $classified_by_user_id
 * @property Carbon|null $classified_at
 * @property ?int $reference_price_minor
 * @property ?int $reference_price_tax_excl_minor
 * @property int $minor_unit_exponent
 */
final class ProviderProduct extends Model
{
    public const TYPE_SUBSCRIPTION_PLAN = 'subscription_plan';

    public const TYPE_ACCESS_FEE = 'access_fee';

    public const TYPE_STANDBY = 'standby';

    public const TYPE_DATA_BLOCK = 'data_block';

    /**
     * The subscription a data-block plan's line is on (a Priority line's
     * terminal access fee): what its plan maps to, never a fixed plan.
     */
    public const TYPE_DATA_BLOCK_BASE = 'data_block_base';

    /** A one-time top-up, bought inside one cycle. Never a plan, never a recurring block. */
    public const TYPE_DATA_TOP_UP = 'data_top_up';

    public const TYPE_UNKNOWN = 'unknown';

    protected $table = 'provider_products';

    protected $fillable = [
        'product_id', 'region_code', 'currency', 'product_type', 'is_standby',
        'data_allowance_gb', 'is_unlimited', 'reference_price_minor',
        'reference_price_tax_excl_minor', 'minor_unit_exponent', 'display_name',
        'metadata', 'last_seen_at',
    ];

    protected $casts = [
        'is_standby' => 'boolean',
        'is_unlimited' => 'boolean',
        'data_allowance_gb' => 'integer',
        'reference_price_minor' => 'integer',
        'reference_price_tax_excl_minor' => 'integer',
        'minor_unit_exponent' => 'integer',
        'metadata' => 'array',
        'last_seen_at' => 'datetime',
        'classified_at' => 'datetime',
    ];

    /** @return HasMany<CommercialPlanProductMap> */
    public function mappings(): HasMany
    {
        return $this->hasMany(CommercialPlanProductMap::class, 'provider_product_id');
    }

    public function isSubscriptionPlan(): bool
    {
        // Legacy ids are approved by the server-owned write allow-list.
        // Newly captured SKUs need an explicit, audited admin classification.
        // A recognised Priority id never is one, whatever a person once
        // classified it as: its identity is the server's (2026-10-31).
        return $this->product_type === self::TYPE_SUBSCRIPTION_PLAN
            && ! ProviderDataBlockProducts::isRecognized($this->product_id)
            && (array_key_exists($this->product_id, ProviderPlanValue::knownProductIds())
                || ($this->classified_by_user_id !== null && $this->classified_at !== null));
    }

    /**
     * A data-block plan's subscription, approved the same two ways: an id the
     * server recognises from a real read, or an audited classification.
     */
    public function isDataBlockBase(): bool
    {
        return $this->product_type === self::TYPE_DATA_BLOCK_BASE && $this->isApproved();
    }

    /** A recurring data block an administrator may attach to a block size. */
    public function isApprovedDataBlock(): bool
    {
        return $this->product_type === self::TYPE_DATA_BLOCK && $this->isApproved();
    }

    /**
     * Whether this product may be the subscription of `$plan`: a data-block
     * plan only on a data-block base, a fixed plan only on a subscription. A
     * Priority access fee is never a fixed plan's SKU, and a Roam plan never
     * sells by blocks.
     */
    public function servesPlan(CommercialPlan $plan): bool
    {
        return ! $this->is_standby && ($plan->hasDataBlocks() ? $this->isDataBlockBase() : $this->isSubscriptionPlan());
    }

    /**
     * The block's size, or null when nobody has shown it: the recognised id's
     * own, else a whole number of GB the capture read (Starlink counts in
     * bytes, 50 GB = 50 000 000 000).
     */
    public function blockSizeGb(): ?int
    {
        $recognized = ProviderDataBlockProducts::recognized($this->product_id);
        if ($recognized !== null) {
            return $recognized['size_gb'];
        }
        $bytes = is_array($this->metadata) ? ($this->metadata['data_amount_bytes'] ?? null) : null;

        return is_int($bytes) && $bytes > 0 && $bytes % 1_000_000_000 === 0 ? intdiv($bytes, 1_000_000_000) : null;
    }

    /** The type a recognised data-block id is captured as, or null for any other id. */
    public static function recognizedType(string $productId): ?string
    {
        return match (ProviderDataBlockProducts::recognized($productId)['role'] ?? null) {
            ProviderDataBlockProducts::ROLE_BASE => self::TYPE_DATA_BLOCK_BASE,
            ProviderDataBlockProducts::ROLE_BLOCK => self::TYPE_DATA_BLOCK,
            ProviderDataBlockProducts::ROLE_TOP_UP => self::TYPE_DATA_TOP_UP,
            default => null,
        };
    }

    /**
     * A recognised id is approved by its recognition ALONE — the type a real
     * read showed — and a classification of it counts for nothing, so one
     * made before the server knew the id cannot keep it approved as anything
     * else. Any other id needs an audited classification.
     */
    private function isApproved(): bool
    {
        $recognized = self::recognizedType($this->product_id);
        if ($recognized !== null) {
            return $recognized === $this->product_type;
        }

        return $this->classified_by_user_id !== null && $this->classified_at !== null;
    }
}
