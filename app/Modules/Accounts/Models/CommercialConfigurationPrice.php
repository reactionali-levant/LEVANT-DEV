<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Models;

use App\Modules\Accounts\Models\Concerns\AppendOnlyPriceVersion;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One version of a configuration's fixed FINAL selling price — the whole price,
 * never a surcharge on the component formula.
 *
 * @property int $id
 * @property int $commercial_plan_configuration_id
 * @property string $currency
 * @property int $minor_unit_exponent
 * @property int $sell_price_minor
 * @property ?int $supplier_price_minor
 */
final class CommercialConfigurationPrice extends Model
{
    use AppendOnlyPriceVersion;

    protected $table = 'commercial_configuration_prices';

    protected $fillable = [
        'commercial_plan_configuration_id', 'currency', 'minor_unit_exponent',
        'sell_price_minor', 'supplier_price_minor', 'effective_from', 'effective_to',
    ];

    protected $casts = [
        'minor_unit_exponent' => 'integer',
        'sell_price_minor' => 'integer',
        'supplier_price_minor' => 'integer',
        'effective_from' => 'datetime',
        'effective_to' => 'datetime',
    ];

    protected static function immutableColumns(): array
    {
        return ['commercial_plan_configuration_id', 'currency', 'minor_unit_exponent', 'sell_price_minor', 'supplier_price_minor', 'effective_from'];
    }

    /** @return BelongsTo<CommercialPlanConfiguration, self> */
    public function configuration(): BelongsTo
    {
        return $this->belongsTo(CommercialPlanConfiguration::class, 'commercial_plan_configuration_id');
    }
}
