<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One month's pinned split day — and the row invoice generation locks.
 *
 * Two jobs, both load-bearing.
 *
 * THE ANCHOR makes a policy change safe. Move the split from 15 to 10 on 20
 * October while an invoice for 1-15 exists, and a generator re-resolving the
 * policy would offer period B as 11-31 — billing days 11 to 15 to a
 * classification twice. Once October is anchored at 15, its periods are 1-15 and
 * 16-31 and nothing else is representable for that month.
 *
 * THE LOCK makes the anchor hold under concurrency. Two people pressing Generate
 * in the same second is ordinary; without `SELECT ... FOR UPDATE` on this row
 * both read "not pinned yet" and both write one. The lock also serialises the
 * revision decision, so two identical requests cannot both conclude "no batch
 * exists" and produce two revisions of the same period.
 *
 * @property string $billing_month `YYYY-MM`
 * @property int $split_day
 */
final class ProviderBillingInvoiceMonth extends Model
{
    protected $table = 'provider_billing_invoice_months';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['split_day' => 'integer'];
    }

    public function pinnedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'pinned_by_user_id');
    }

    public function batches(): HasMany
    {
        return $this->hasMany(ProviderBillingInvoiceBatch::class, 'invoice_month_id');
    }
}
