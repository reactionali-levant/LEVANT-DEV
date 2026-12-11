<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A plan LEVANT sells. Prices and provider mappings live in their own tables.
 *
 * `status` and `archived_at` are a state machine owned by `PlanCatalogService`
 * and are deliberately NOT mass-assignable — a plan goes draft → active →
 * disabled and is archived, never deleted while referenced.
 *
 * @property int $id
 * @property string $key
 * @property string $name_ar
 * @property ?string $description
 * @property ?int $data_allowance_gb
 * @property bool $is_unlimited
 * @property string $status
 * @property bool $visible_in_new_activation
 * @property bool $visible_in_plan_change
 * @property bool $plan_change_immediate_enabled
 * @property bool $plan_change_next_cycle_enabled
 * @property int $sort_order
 * @property string $configuration_kind
 * @property ?string $pricing_method
 * @property ?int $min_total_blocks
 */
final class CommercialPlan extends Model
{
    public const STATUS_DRAFT = 'draft';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_DISABLED = 'disabled';

    public const STATUS_ARCHIVED = 'archived';

    public const DIRECTION_PLAN_CHANGE = 'plan_change';

    public const DIRECTION_NEW_ACTIVATION = 'new_activation';

    /** Sold as one product at one price — every plan before data blocks. */
    public const KIND_FIXED = 'fixed';

    /** Sold as a base subscription plus data blocks, by published configuration. */
    public const KIND_DATA_BLOCKS = 'data_blocks';

    /** A `data_blocks` plan priced by each configuration's own final price. */
    public const PRICING_FIXED = 'fixed';

    /**
     * A `data_blocks` plan priced by base + blocks — except a configuration with
     * its own fixed price, which replaces the formula (owner, 2026-10-30).
     */
    public const PRICING_COMPONENT = 'component';

    protected $table = 'commercial_plans';

    /** State fields (`status`, `archived_at`) are set by the service via forceFill. */
    protected $fillable = [
        'key', 'name_ar', 'description', 'data_allowance_gb', 'is_unlimited',
        'visible_in_new_activation', 'visible_in_plan_change', 'sort_order',
        'service_type', 'eligibility', 'plan_change_immediate_enabled', 'plan_change_next_cycle_enabled',
        'configuration_kind', 'pricing_method', 'min_total_blocks',
    ];

    protected $casts = [
        'data_allowance_gb' => 'integer',
        'is_unlimited' => 'boolean',
        'visible_in_new_activation' => 'boolean',
        'visible_in_plan_change' => 'boolean',
        'plan_change_immediate_enabled' => 'boolean',
        'plan_change_next_cycle_enabled' => 'boolean',
        'sort_order' => 'integer',
        'min_total_blocks' => 'integer',
        'eligibility' => 'array',
        'archived_at' => 'datetime',
    ];

    /** @return HasMany<CommercialPlanPrice> */
    public function prices(): HasMany
    {
        return $this->hasMany(CommercialPlanPrice::class, 'commercial_plan_id');
    }

    /** @return HasMany<CommercialPlanProductMap> */
    public function providerMappings(): HasMany
    {
        return $this->hasMany(CommercialPlanProductMap::class, 'commercial_plan_id');
    }

    /** @return HasMany<CommercialPlanBlockRule> */
    public function blockRules(): HasMany
    {
        return $this->hasMany(CommercialPlanBlockRule::class, 'commercial_plan_id');
    }

    /** @return HasMany<CommercialPlanConfiguration> */
    public function configurations(): HasMany
    {
        return $this->hasMany(CommercialPlanConfiguration::class, 'commercial_plan_id');
    }

    /** @return HasMany<CommercialBlockPrice> */
    public function blockPrices(): HasMany
    {
        return $this->hasMany(CommercialBlockPrice::class, 'commercial_plan_id');
    }

    /** Sold by data-block configuration rather than as one fixed product. */
    public function hasDataBlocks(): bool
    {
        return $this->configuration_kind === self::KIND_DATA_BLOCKS;
    }

    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }

    public function isArchived(): bool
    {
        return $this->status === self::STATUS_ARCHIVED;
    }

    /** Visible for an operation direction AND active — the catalog's offer test. */
    public function isOfferableFor(string $direction): bool
    {
        if (! $this->isActive()) {
            return false;
        }

        return match ($direction) {
            self::DIRECTION_PLAN_CHANGE => $this->visible_in_plan_change,
            self::DIRECTION_NEW_ACTIVATION => $this->visible_in_new_activation,
            default => false,
        };
    }

    /** @param Builder<self> $query */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_ACTIVE);
    }

    /**
     * Plans sold as one product. Every consumer that reads a plan's single
     * price (`offer()`, `customerOffersAnyRegion()`) must stay on these: a
     * `data_blocks` plan's `commercial_plan_prices` row is its BASE price, and
     * offering it as the plan's price would sell the base without its blocks.
     *
     * @param  Builder<self>  $query
     */
    public function scopeFixedProduct(Builder $query): Builder
    {
        return $query->where('configuration_kind', self::KIND_FIXED);
    }
}
