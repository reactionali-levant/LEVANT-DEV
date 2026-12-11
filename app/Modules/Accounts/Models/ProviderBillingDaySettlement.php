<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Models;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * LEVANT's settlement with the SUPPLIER for one payment day.
 *
 * Not a Starlink payment. See the 2026-09-12 migration for why this is its own
 * table rather than a flag beside `provider_paid_at`.
 *
 * @property string $settlement_scope
 * @property CarbonImmutable $paid_on
 * @property CarbonImmutable $paid_at
 * @property int $paid_by_user_id
 * @property CarbonImmutable|null $reverted_at
 * @property int|null $reverted_by_user_id
 */
final class ProviderBillingDaySettlement extends Model
{
    protected $table = 'provider_billing_day_settlements';

    /**
     * Written through the service only.
     *
     * Empty for the same reason `ProviderBillingEntry`'s is: these columns are
     * a financial declaration, and a mass assignment is how one becomes
     * settable from a request body nobody reviewed.
     *
     * @var list<string>
     */
    protected $fillable = [];

    /** @return array<string,string> */
    protected function casts(): array
    {
        return [
            'paid_on' => 'immutable_date',
            'paid_at' => 'immutable_datetime',
            'reverted_at' => 'immutable_datetime',
        ];
    }

    /**
     * The state, derived — there is no status column to disagree with it.
     *
     * A row that exists and has not been reverted IS the settlement. Storing a
     * separate `status` beside `reverted_at` would create two answers that can
     * drift, and the one people would trust is whichever the screen read.
     */
    public function isPaid(): bool
    {
        return $this->reverted_at === null;
    }

    /** @return BelongsTo<User,$this> */
    public function paidBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'paid_by_user_id');
    }

    /** @return BelongsTo<User,$this> */
    public function revertedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reverted_by_user_id');
    }
}
