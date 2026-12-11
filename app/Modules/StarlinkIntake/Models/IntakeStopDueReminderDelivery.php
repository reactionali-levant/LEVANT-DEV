<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One recipient of one reminder cycle: written `sending` when the cycle is
 * claimed, then `sent`, `failed` or `uncertain`. Never retried in place — a
 * failed cycle is followed by a new one, addressed to whoever is responsible
 * THEN, so a reminder is never bound to an Operator who has since stopped
 * owning the request.
 *
 * @property int $id
 * @property int $reminder_id
 * @property int $cycle
 * @property int|null $operator_id
 * @property string $telegram_chat_id
 * @property string $status sending|sent|failed|uncertain
 * @property Carbon $attempted_at
 * @property int|null $telegram_message_id
 * @property string|null $error_code
 */
final class IntakeStopDueReminderDelivery extends Model
{
    public const STATUS_SENDING = 'sending';

    public const STATUS_SENT = 'sent';

    public const STATUS_FAILED = 'failed';

    public const STATUS_UNCERTAIN = 'uncertain';

    protected $table = 'intake_stop_due_reminder_deliveries';

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'cycle' => 'integer',
            'attempted_at' => 'datetime',
            'telegram_message_id' => 'integer',
        ];
    }

    /** @return BelongsTo<IntakeStopDueReminder, $this> */
    public function reminder(): BelongsTo
    {
        return $this->belongsTo(IntakeStopDueReminder::class, 'reminder_id');
    }
}
