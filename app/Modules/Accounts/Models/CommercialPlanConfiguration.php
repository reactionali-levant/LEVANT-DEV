<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Models;

use App\Modules\Accounts\ValueObjects\BlockQuantities;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use RuntimeException;

/**
 * One published-or-not combination of a `data_blocks` plan's blocks. Written
 * only by `PlanConfigurationService`. Its quantities never change once the row
 * exists — quotes and requests name this row — so a different combination is a
 * different row; only publication and order move.
 *
 * @property int $id
 * @property int $commercial_plan_id
 * @property string $blocks_key
 * @property array<string,int> $block_quantities size (GB) => quantity
 * @property int $total_data_gb
 * @property bool $published_new_activation
 * @property bool $published_plan_change
 * @property int $sort_order
 */
final class CommercialPlanConfiguration extends Model
{
    private const IMMUTABLE = ['commercial_plan_id', 'blocks_key', 'block_quantities', 'total_data_gb'];

    protected $table = 'commercial_plan_configurations';

    protected $fillable = [
        'commercial_plan_id', 'blocks_key', 'block_quantities', 'total_data_gb',
        'published_new_activation', 'published_plan_change', 'sort_order',
    ];

    protected $casts = [
        'block_quantities' => 'array',
        'total_data_gb' => 'integer',
        'published_new_activation' => 'boolean',
        'published_plan_change' => 'boolean',
        'sort_order' => 'integer',
    ];

    protected static function booted(): void
    {
        self::updating(function (self $configuration): void {
            foreach (array_keys($configuration->getDirty()) as $column) {
                if (in_array($column, self::IMMUTABLE, true)) {
                    throw new RuntimeException("commercial_plan_configuration_immutable: {$column}");
                }
            }
        });

        self::deleting(function (): void {
            throw new RuntimeException('commercial_plan_configuration_undeletable');
        });
    }

    /** @return BelongsTo<CommercialPlan, self> */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(CommercialPlan::class, 'commercial_plan_id');
    }

    /** @return HasMany<CommercialConfigurationPrice> */
    public function prices(): HasMany
    {
        return $this->hasMany(CommercialConfigurationPrice::class, 'commercial_plan_configuration_id');
    }

    public function quantities(): BlockQuantities
    {
        return BlockQuantities::fromStored($this->block_quantities);
    }

    public function isPublishedFor(string $direction): bool
    {
        return match ($direction) {
            CommercialPlan::DIRECTION_NEW_ACTIVATION => $this->published_new_activation,
            CommercialPlan::DIRECTION_PLAN_CHANGE => $this->published_plan_change,
            default => false,
        };
    }
}
