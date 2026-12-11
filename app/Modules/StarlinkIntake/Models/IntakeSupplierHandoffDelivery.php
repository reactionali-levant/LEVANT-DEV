<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One Telegram message a supplier handoff owes — the supplier's card, the
 * Operator's notice, or the requester's ordinary completion message after a
 * «✅» finished their request (never a word about the handoff) — as a durable
 * delivery row. See the handoff migration for the states.
 *
 * @property int $id
 * @property int $handoff_id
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
final class IntakeSupplierHandoffDelivery extends Model
{
    public const TO_SUPPLIER = 'supplier';

    public const TO_OPERATOR = 'operator';

    public const TO_REQUESTER = 'requester';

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

    public function handoff(): BelongsTo
    {
        return $this->belongsTo(IntakeSupplierHandoff::class, 'handoff_id');
    }
}
