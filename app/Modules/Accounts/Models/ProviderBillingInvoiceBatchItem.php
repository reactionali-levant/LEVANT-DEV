<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Models;

use App\Modules\Accounts\ValueObjects\MoneyCents;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One provider billing entry as it appeared in one generated invoice.
 *
 * The two fingerprints are the entire diff mechanism, and they are separate on
 * purpose. Finance needs to distinguish "the supplier corrected an amount" from
 * "somebody moved this device to another classification" — operationally
 * different events that one combined hash would flatten into "something
 * changed". Both are computed over CANONICALISED values, never raw driver
 * output: the same unchanged row must hash identically on SQLite and MySQL, or
 * every row reports as changed at once and the warning stops meaning anything.
 *
 * @property string $billing_fingerprint
 * @property string $master_data_fingerprint
 * @property int|null $commercial_plan_price_id
 * @property int|null $commercial_price_quote_id
 * @property bool|null $is_free
 * @property int|null $supplier_amount_minor
 * @property int|null $supplier_baseline_minor
 * @property int|null $sell_price_minor
 * @property string|null $pricing_policy
 */
final class ProviderBillingInvoiceBatchItem extends Model
{
    protected $table = 'provider_billing_invoice_batch_items';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'classification_id' => 'integer',
            // Same reason as the batch total: the scale is part of the figure,
            // and a float is never allowed near money here.
            'customer_due_usd' => 'decimal:2',
            'commercial_plan_price_id' => 'integer',
            'commercial_price_quote_id' => 'integer',
            'is_free' => 'boolean',
            // Frozen supplier-ratio inputs for a row issued under that policy.
            'supplier_amount_minor' => 'integer',
            'supplier_baseline_minor' => 'integer',
            'sell_price_minor' => 'integer',
        ];
    }

    /**
     * Whether this item was issued in the free bucket (مجاني).
     *
     * Recorded on every item since `2026_10_29_000007`. An item from before it
     * carries null and is read from its due, which was exact until then: a free
     * row was always issued at 0.00 and every other row at 65.00 or more
     * (`CustomerDueAmount::forEntry()`), and a commercial price id was written
     * only on a row priced as not free. The column exists because that reading
     * stops being exact once a 0.00 commercial price is issued. A quote item
     * never needs the reading: `commercial_price_quote_id` arrived after
     * `is_free`, so every item that carries a quote also carries its bucket.
     */
    public function issuedFree(): bool
    {
        if ($this->is_free !== null) {
            return $this->is_free;
        }

        return $this->commercial_plan_price_id === null
            && MoneyCents::fromDecimalString((string) $this->customer_due_usd) === 0;
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(ProviderBillingInvoiceBatch::class, 'batch_id');
    }

    public function entry(): BelongsTo
    {
        return $this->belongsTo(ProviderBillingEntry::class, 'provider_billing_entry_id');
    }

    public function commercialPlanPrice(): BelongsTo
    {
        return $this->belongsTo(CommercialPlanPrice::class, 'commercial_plan_price_id');
    }

    public function commercialPriceQuote(): BelongsTo
    {
        return $this->belongsTo(CommercialPriceQuote::class, 'commercial_price_quote_id');
    }
}
