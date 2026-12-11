<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One Telegram message a reactivation payment follow-up owes — the supplier's
 * card, or after completion the owning Operator's notice — as a durable
 * delivery row. See the follow-up migration for the states.
 *
 * @property int $id
 * @property int $followup_id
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
final class ReactivationPaymentFollowUpDelivery extends Model
{
    public const TO_SUPPLIER = 'supplier';

    public const TO_OPERATOR = 'operator';

    /** Not sent: nobody was owed it any more when the send came round. */
    public const STATUS_SUPERSEDED = 'superseded';

    protected $table = 'intake_reactivation_payment_followup_deliveries';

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

    /** @return BelongsTo<ReactivationPaymentFollowUp, $this> */
    public function followUp(): BelongsTo
    {
        return $this->belongsTo(ReactivationPaymentFollowUp::class, 'followup_id');
    }
}
