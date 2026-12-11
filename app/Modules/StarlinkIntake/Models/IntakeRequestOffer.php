<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One «📌 حجز الطلب» card on one Operator's phone — where it is, so it can be
 * retired once somebody else claims the request. A record of delivery, never
 * of authority.
 *
 * @property int $id
 * @property int $submission_id
 * @property int|null $operator_id
 * @property string $telegram_chat_id
 * @property int|null $telegram_message_id
 * @property string $state
 */
final class IntakeRequestOffer extends Model
{
    public const STATE_OPEN = 'open';

    public const STATE_CLAIMED = 'claimed';

    public const STATE_RETIRED = 'retired';

    public const STATE_RETIRE_FAILED = 'retire_failed';

    protected $fillable = ['submission_id', 'operator_id', 'telegram_chat_id', 'telegram_message_id', 'state', 'retired_at'];

    protected function casts(): array
    {
        return [
            'telegram_message_id' => 'integer',
            'retired_at' => 'datetime',
        ];
    }

    public function submission(): BelongsTo
    {
        return $this->belongsTo(IntakeSubmission::class, 'submission_id');
    }
}
