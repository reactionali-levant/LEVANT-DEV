<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Models;

use App\Models\User;
use App\Modules\Accounts\ValueObjects\InvoicePeriod;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One generated invoice period, at one revision.
 *
 * ## A revision is always COMPLETE
 *
 * Rev 2 is not "the entries that arrived after Rev 1" — it is the whole period
 * again, and its ZIP holds every classification file, not only the one a late
 * entry landed in. There is no supplement artifact anywhere in this model. The
 * "2 new entries since the last invoice" line an operator sees is a DIFF
 * computed against live data; it is never itself a stored document.
 *
 * ## Identity is not the dates
 *
 * `(invoice_month_id, period_index, revision)` identifies a batch.
 * `period_start`, `period_end` and `split_day_used` are recorded as EVIDENCE of
 * what was generated — dates disagreeing with the month's anchor would be a
 * defect, and writing them down is how such a defect becomes visible rather
 * than silent.
 *
 * ## The month is the anchor, not a column
 *
 * A batch points at `provider_billing_invoice_months` by foreign key, so an
 * official invoice for a month with no fixed split day cannot be written at
 * all. Carrying `billing_month` here as well would be a second answer to the
 * same question, free to disagree with the anchor that actually decided the
 * dates.
 *
 * @property int $invoice_month_id
 * @property string $period_index
 * @property int $revision
 */
final class ProviderBillingInvoiceBatch extends Model
{
    protected $table = 'provider_billing_invoice_batches';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'period_start' => 'date',
            'period_end' => 'date',
            'revision' => 'integer',
            'split_day_used' => 'integer',
            'entry_count' => 'integer',
            'classification_file_count' => 'integer',
            'unclassified_count' => 'integer',
            // A string with its scale kept, never a float. SQLite has no
            // DECIMAL type and hands back `260` where MySQL hands back
            // `260.00`, so without this the same invoice total reads
            // differently depending on which engine answered.
            'total_customer_due_usd' => 'decimal:2',
            'generated_at' => 'datetime',
        ];
    }

    public function invoiceMonth(): BelongsTo
    {
        return $this->belongsTo(ProviderBillingInvoiceMonth::class, 'invoice_month_id');
    }

    /** The month this batch belongs to, read through its anchor. */
    public function billingMonth(): string
    {
        return $this->invoiceMonth->billing_month;
    }

    public function items(): HasMany
    {
        return $this->hasMany(ProviderBillingInvoiceBatchItem::class, 'batch_id');
    }

    public function generatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'generated_by_user_id');
    }

    public function isPeriodA(): bool
    {
        return $this->period_index === InvoicePeriod::INDEX_A;
    }
}
