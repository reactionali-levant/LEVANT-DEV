<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Models;

use App\Models\User;
use App\Modules\Accounts\ValueObjects\BillingAccountKey;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A billing mailbox slot, held while the extension writes the contact.
 *
 * Temporary by construction: it either becomes a `billing_account` on the
 * account row or it lapses. `active_slot` is 1 for exactly as long as it holds
 * capacity and NULL afterwards, which is what the unique index keys on.
 *
 * @property int $id
 * @property string $public_id
 * @property string $billing_account
 * @property int $billing_day
 * @property string|null $previous_billing_account
 * @property int $starlink_account_id
 * @property int|null $user_id
 * @property string $status
 * @property int|null $active_slot
 * @property Carbon $expires_at
 * @property Carbon|null $committed_at
 */
final class BillingAccountReservation extends Model
{
    /** Holding a slot. The only status with `active_slot = 1`. */
    public const STATUS_ACTIVE = 'active';

    /** The account row carries the mailbox now; the slot moved, it did not free. */
    public const STATUS_COMMITTED = 'committed';

    /** The Starlink write failed, or the caller gave the slot back. */
    public const STATUS_RELEASED = 'released';

    /** Nobody came back. Settled lazily — see BillingAccountAllocator. */
    public const STATUS_EXPIRED = 'expired';

    protected $table = 'billing_account_reservations';

    protected $fillable = [
        'public_id',
        'billing_account',
        'billing_day',
        'previous_billing_account',
        'starlink_account_id',
        'user_id',
        'status',
        'active_slot',
        'expires_at',
        'committed_at',
    ];

    protected $casts = [
        'billing_day' => 'integer',
        'starlink_account_id' => 'integer',
        'user_id' => 'integer',
        'active_slot' => 'integer',
        'expires_at' => 'datetime',
        'committed_at' => 'datetime',
    ];

    public function account(): BelongsTo
    {
        return $this->belongsTo(StarlinkAccount::class, 'starlink_account_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * Rows that are still holding capacity right now.
     *
     * Both halves matter. `active_slot = 1` is the state; `expires_at > now()`
     * is the clock. Filtering on the state alone would keep an abandoned tab's
     * slot charged until something wrote to the row — and nothing is scheduled
     * to (`routes/console.php:26`: cron has never run `schedule:run` here).
     */
    public function scopeHolding(Builder $query): Builder
    {
        return $query->where('active_slot', 1)->where('expires_at', '>', now());
    }

    public function key(): BillingAccountKey
    {
        return BillingAccountKey::parse($this->billing_account);
    }

    public function hasLapsed(): bool
    {
        return $this->expires_at->isPast();
    }
}
