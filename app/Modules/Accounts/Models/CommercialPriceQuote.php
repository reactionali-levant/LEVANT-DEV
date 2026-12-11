<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Models;

use App\Modules\Accounts\ValueObjects\MinorUnits;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use RuntimeException;

/**
 * The frozen price of one requested configuration. Insert-only: once written,
 * no column changes and the row is never deleted, because the request that
 * names it, the account billed from it and every invoice item that froze it
 * must keep the figure the requester was shown.
 *
 * Written only by `ConfigurationQuoter::freeze()`, inside the transaction that
 * files the request.
 *
 * @property int $id
 * @property int $commercial_plan_id
 * @property int $commercial_plan_configuration_id
 * @property string $direction
 * @property array<string,int> $block_quantities
 * @property int $total_data_gb
 * @property string $currency
 * @property int $minor_unit_exponent
 * @property string $pricing_basis
 * @property ?int $configuration_price_id
 * @property ?int $base_price_id
 * @property list<array<string,mixed>> $components
 * @property int $final_sell_price_minor
 * @property ?int $final_supplier_price_minor
 * @property string $name_snapshot
 */
final class CommercialPriceQuote extends Model
{
    /** The configuration's own fixed final price priced it. */
    public const BASIS_FIXED_PRICE = 'fixed_price';

    /** Base price plus each block's unit price × quantity priced it. */
    public const BASIS_COMPONENT_FORMULA = 'component_formula';

    protected $table = 'commercial_price_quotes';

    protected $fillable = [
        'commercial_plan_id', 'commercial_plan_configuration_id', 'direction', 'block_quantities',
        'total_data_gb', 'currency', 'minor_unit_exponent', 'pricing_basis', 'configuration_price_id',
        'base_price_id', 'components', 'final_sell_price_minor', 'final_supplier_price_minor', 'name_snapshot',
    ];

    protected $casts = [
        'block_quantities' => 'array',
        'total_data_gb' => 'integer',
        'minor_unit_exponent' => 'integer',
        'configuration_price_id' => 'integer',
        'base_price_id' => 'integer',
        'components' => 'array',
        'final_sell_price_minor' => 'integer',
        'final_supplier_price_minor' => 'integer',
    ];

    protected static function booted(): void
    {
        self::updating(function (): void {
            throw new RuntimeException('commercial_price_quote_immutable');
        });

        self::deleting(function (): void {
            throw new RuntimeException('commercial_price_quote_undeletable');
        });
    }

    /** @return BelongsTo<CommercialPlan, self> */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(CommercialPlan::class, 'commercial_plan_id');
    }

    /** @return BelongsTo<CommercialPlanConfiguration, self> */
    public function configuration(): BelongsTo
    {
        return $this->belongsTo(CommercialPlanConfiguration::class, 'commercial_plan_configuration_id');
    }

    public function finalSellPriceDecimal(): string
    {
        return MinorUnits::toDecimal($this->final_sell_price_minor, $this->minor_unit_exponent);
    }
}
