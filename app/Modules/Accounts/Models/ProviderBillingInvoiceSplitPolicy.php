<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Which split day was in force from a given month onwards.
 *
 * This replaced a singleton holding "the current split day". The singleton was
 * correct for the month in progress and wrong for every older month nobody had
 * invoiced yet: with no anchor to protect it, such a month resolved against the
 * LIVE setting, so a policy written in November silently redefined the October
 * that closed before it. An effective-dated row cannot do that — October
 * resolves the policy effective for October, whenever the question is asked.
 *
 * `effective_from_month` is UNIQUE. Two policies effective from one month is a
 * contradiction, and allowing it would let row order decide which one counts.
 *
 * A change made DURING October takes effect from November: the owner's rule is
 * that a split change never reinterprets the month it was made in.
 *
 * @property string $effective_from_month `YYYY-MM`
 * @property int $split_day
 */
final class ProviderBillingInvoiceSplitPolicy extends Model
{
    /** The split day when no policy has ever been written. */
    public const DEFAULT_SPLIT_DAY = 15;

    protected $table = 'provider_billing_invoice_split_policies';

    /** Written through the service with forceFill; never mass-assigned. */
    protected $guarded = ['id', 'effective_from_month', 'split_day', 'updated_by_user_id'];

    protected function casts(): array
    {
        return ['split_day' => 'integer'];
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by_user_id');
    }
}
