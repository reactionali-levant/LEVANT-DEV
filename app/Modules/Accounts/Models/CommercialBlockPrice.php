<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Models;

use App\Modules\Accounts\Models\Concerns\AppendOnlyPriceVersion;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One version of LEVANT's selling price for a single block of one size on a
 * plan. Entered by an administrator; never the provider's block price.
 *
 * @property int $id
 * @property int $commercial_plan_id
 * @property int $block_size_gb
 * @property string $currency
 * @property int $minor_unit_exponent
 * @property int $unit_sell_price_minor
 * @property ?int $unit_supplier_price_minor
 */
final class CommercialBlockPrice extends Model
{
    use AppendOnlyPriceVersion;

    protected $table = 'commercial_block_prices';

    protected $fillable = [
        'commercial_plan_id', 'block_size_gb', 'currency', 'minor_unit_exponent',
        'unit_sell_price_minor', 'unit_supplier_price_minor', 'effective_from', 'effective_to',
    ];

    protected $casts = [
        'block_size_gb' => 'integer',
        'minor_unit_exponent' => 'integer',
        'unit_sell_price_minor' => 'integer',
        'unit_supplier_price_minor' => 'integer',
        'effective_from' => 'datetime',
        'effective_to' => 'datetime',
    ];

    protected static function immutableColumns(): array
    {
        return ['commercial_plan_id', 'block_size_gb', 'currency', 'minor_unit_exponent', 'unit_sell_price_minor', 'unit_supplier_price_minor', 'effective_from'];
    }

    /** @return BelongsTo<CommercialPlan, self> */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(CommercialPlan::class, 'commercial_plan_id');
    }
}
