<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One Starlink invoice that a supplier payment settled.
 *
 * A snapshot of what the provider said, at the moment it said it. Nothing here
 * is derived and nothing is recomputed later: if Starlink reissues an invoice
 * or an amount changes, September's record must still show what September's
 * payment was applied to.
 *
 * ## It carries no money of its own
 *
 * `invoice_total_amount` is the INVOICE's total as the provider published it.
 * It is not the portion of the payment applied to this invoice, and the two are
 * only equal in the simple case. Partial payments, credits and deposits all
 * break the equality, so no consumer may sum this column and call the result
 * supplier cost — the payment amount lives on the parent and is counted once.
 *
 * @property int $id
 * @property int $provider_billing_entry_id
 * @property string $invoice_number
 * @property string|null $account_number_snapshot
 * @property Carbon|null $invoice_created_at
 * @property Carbon|null $invoice_due_at
 * @property string|null $invoice_total_amount
 * @property string|null $invoice_currency
 * @property int|null $invoice_type_raw
 * @property int|null $invoice_status_raw
 */
final class ProviderBillingEntryInvoice extends Model
{
    protected $table = 'provider_billing_entry_invoices';

    /**
     * Deliberately empty, exactly as on the parent.
     *
     * Every column is a provider snapshot the attribution service writes by
     * name. There is no request shape that becomes an invoice row directly.
     *
     * @var list<string>
     */
    protected $fillable = [];

    protected function casts(): array
    {
        return [
            'invoice_created_at' => 'datetime',
            'invoice_due_at' => 'date',
            // A string through PHP, like every other money column here.
            'invoice_total_amount' => 'decimal:2',
        ];
    }

    /** @return BelongsTo<ProviderBillingEntry,$this> */
    public function entry(): BelongsTo
    {
        return $this->belongsTo(ProviderBillingEntry::class, 'provider_billing_entry_id');
    }
}
