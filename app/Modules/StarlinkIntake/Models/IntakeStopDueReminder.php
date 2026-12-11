<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A near-due reminder armed for one revision of an open stop request — see
 * the migration for the whole model.
 *
 * Request lifecycle state: it never writes the account, and its due date is a
 * snapshot that the account's monthly rollover does not move.
 *
 * @property int $id
 * @property int $submission_id
 * @property int $command_revision
 * @property string $command
 * @property int|null $starlink_account_id
 * @property string $account_number
 * @property Carbon $payment_due_date
 * @property Carbon $qualified_on
 * @property int $days_until_due
 * @property string $business_timezone
 * @property string $status active|ended
 * @property string|null $ended_reason
 * @property Carbon|null $ended_at
 * @property Carbon|null $next_reminder_at
 * @property Carbon|null $claimed_at
 * @property int|null $claim_cycle
 * @property int $cycle
 * @property int $delivered_count
 * @property int $consecutive_failures
 * @property Carbon|null $first_sent_at
 * @property Carbon|null $last_sent_at
 * @property Carbon|null $unreachable_since
 */
final class IntakeStopDueReminder extends Model
{
    public const STATUS_ACTIVE = 'active';

    public const STATUS_ENDED = 'ended';

    public const ENDED_DONE = 'request_done';

    public const ENDED_NOT_DONE = 'request_not_done';

    public const ENDED_DELETED = 'request_deleted';

    /** An approved conversion made the request something other than a stop. */
    public const ENDED_CONVERTED = 'converted';

    /** The request moved to a revision this reminder was not armed for. */
    public const ENDED_REVISION_CHANGED = 'revision_changed';

    protected $table = 'intake_stop_due_reminders';

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'command_revision' => 'integer',
            'payment_due_date' => 'date',
            'qualified_on' => 'date',
            'days_until_due' => 'integer',
            'ended_at' => 'datetime',
            'next_reminder_at' => 'datetime',
            'claimed_at' => 'datetime',
            'claim_cycle' => 'integer',
            'cycle' => 'integer',
            'delivered_count' => 'integer',
            'consecutive_failures' => 'integer',
            'first_sent_at' => 'datetime',
            'last_sent_at' => 'datetime',
            'unreachable_since' => 'datetime',
        ];
    }

    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }

    /** @return BelongsTo<IntakeSubmission, $this> */
    public function submission(): BelongsTo
    {
        return $this->belongsTo(IntakeSubmission::class, 'submission_id');
    }

    /** @return HasMany<IntakeStopDueReminderDelivery, $this> */
    public function deliveries(): HasMany
    {
        return $this->hasMany(IntakeStopDueReminderDelivery::class, 'reminder_id');
    }
}
