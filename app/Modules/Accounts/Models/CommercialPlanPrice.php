<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Models;

use App\Modules\Accounts\ValueObjects\MinorUnits;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use RuntimeException;

/**
 * One version of a plan's selling price. Append-only: a revision inserts a new
 * row and closes the previous one's `effective_to`. The financial columns are
 * IMMUTABLE once written — the model refuses to change them on an existing row,
 * so a stored invoice or request that referenced this version can never be
 * silently re-priced. Only `effective_to` (closing a version) may change.
 *
 * @property int $id
 * @property int $commercial_plan_id
 * @property ?string $currency
 * @property int $minor_unit_exponent
 * @property int $sell_price_minor
 * @property ?int $supplier_price_minor
 * @property ?int $cost_minor
 * @property string $billing_cycle
 */
final class CommercialPlanPrice extends Model
{
    /** Columns that may never change after the row exists. */
    private const IMMUTABLE = [
        'commercial_plan_id', 'currency', 'minor_unit_exponent', 'sell_price_minor',
        'supplier_price_minor', 'cost_minor', 'billing_cycle', 'fees', 'tax_rate_bp', 'tax_minor', 'effective_from',
    ];

    protected $table = 'commercial_plan_prices';

    protected $fillable = [
        'commercial_plan_id', 'currency', 'minor_unit_exponent', 'sell_price_minor',
        'supplier_price_minor', 'cost_minor', 'billing_cycle', 'fees', 'tax_rate_bp', 'tax_minor',
        'effective_from', 'effective_to',
    ];

    protected $casts = [
        'minor_unit_exponent' => 'integer',
        'sell_price_minor' => 'integer',
        'supplier_price_minor' => 'integer',
        'cost_minor' => 'integer',
        'tax_rate_bp' => 'integer',
        'tax_minor' => 'integer',
        'fees' => 'array',
        'effective_from' => 'datetime',
        'effective_to' => 'datetime',
    ];

    protected static function booted(): void
    {
        // Historical financial information is never rewritten. A revision is a
        // NEW row; the only mutation allowed on an existing one is closing it —
        // setting `effective_to` ONCE, from null. An already-closed row's window
        // is frozen too, because moving it silently re-prices past instants
        // (`currentPrice()` resolves by that window). (Instance save()/increment()
        // fire these events; a mass Builder::update()/delete() bypasses them, as
        // elsewhere in this repo — the service is the only writer.)
        self::updating(function (self $price): void {
            foreach (array_keys($price->getDirty()) as $column) {
                if (in_array($column, self::IMMUTABLE, true)) {
                    throw new RuntimeException("commercial_plan_price_immutable: {$column}");
                }
            }
            if ($price->isDirty('effective_to') && $price->getOriginal('effective_to') !== null) {
                throw new RuntimeException('commercial_plan_price_immutable: effective_to');
            }
        });

        // Append-only: a price row is never destroyed, so a request or invoice
        // that referenced a version always still resolves.
        self::deleting(function (self $price): void {
            throw new RuntimeException('commercial_plan_price_undeletable');
        });
    }

    /** @return BelongsTo<CommercialPlan, self> */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(CommercialPlan::class, 'commercial_plan_id');
    }

    public function isOpen(): bool
    {
        return $this->effective_to === null;
    }

    /** The selling price as a decimal string in its own currency's places. */
    public function sellPriceDecimal(): string
    {
        return MinorUnits::toDecimal($this->sell_price_minor, $this->minor_unit_exponent);
    }
}
