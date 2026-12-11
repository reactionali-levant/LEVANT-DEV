<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * How many blocks of one size a `data_blocks` plan's configuration may carry.
 * Written only by `PlanConfigurationService`; the limits are the
 * administrator's, never a constant read off a provider screen.
 *
 * @property int $id
 * @property int $commercial_plan_id
 * @property int $block_size_gb
 * @property int $min_quantity
 * @property int $max_quantity
 * @property ?int $provider_product_id
 */
final class CommercialPlanBlockRule extends Model
{
    protected $table = 'commercial_plan_block_rules';

    protected $fillable = ['commercial_plan_id', 'block_size_gb', 'min_quantity', 'max_quantity', 'provider_product_id'];

    protected $casts = [
        'block_size_gb' => 'integer',
        'min_quantity' => 'integer',
        'max_quantity' => 'integer',
        'provider_product_id' => 'integer',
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
}
