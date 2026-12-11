<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One Telegram message a supplier task owes — the supplier's card, or the
 * requesting Operator's notice of the answer — as a durable delivery row.
 * There is no requester recipient: a supplier task has no requester.
 *
 * @property int $id
 * @property int $task_id
 * @property string $recipient
 * @property int|null $operator_id
 * @property string $status
 * @property int $attempt_count
 * @property Carbon|null $last_attempt_at
 * @property string|null $telegram_chat_id
 * @property int|null $telegram_topic_id
 * @property int|null $telegram_message_id
 * @property string|null $error_code
 */
final class IntakeSupplierTaskDelivery extends Model
{
    public const TO_SUPPLIER = 'supplier';

    public const TO_OPERATOR = 'operator';

    /** Every recipient a task may owe a message to — and the requester is not one. */
    public const RECIPIENTS = [self::TO_SUPPLIER, self::TO_OPERATOR];

    /** Not sent: nobody was owed it any more when the send came round. */
    public const STATUS_SUPERSEDED = 'superseded';

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'attempt_count' => 'integer',
            'last_attempt_at' => 'datetime',
            'telegram_topic_id' => 'integer',
            'telegram_message_id' => 'integer',
        ];
    }

    public function task(): BelongsTo
    {
        return $this->belongsTo(IntakeSupplierTask::class, 'task_id');
    }
}
