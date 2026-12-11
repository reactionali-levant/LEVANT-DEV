<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One Supervisor's approval card for one conversion — see the migration for
 * the delivery states and why a stale card is `superseded`, never sent.
 *
 * @property int $id
 * @property int $conversion_id
 * @property int $supervisor_id
 * @property int $revision
 * @property string $status
 * @property int $attempt_count
 * @property Carbon|null $last_attempt_at
 * @property string|null $telegram_chat_id
 * @property int|null $telegram_message_id
 * @property string|null $error_code
 */
final class IntakeConversionApprovalDelivery extends Model
{
    /** Not sent: the conversion was decided, a newer revision exists, or the Supervisor may no longer decide it. */
    public const STATUS_SUPERSEDED = 'superseded';

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'revision' => 'integer',
            'attempt_count' => 'integer',
            'last_attempt_at' => 'datetime',
            'telegram_message_id' => 'integer',
        ];
    }

    public function conversion(): BelongsTo
    {
        return $this->belongsTo(IntakeSubmissionConversion::class, 'conversion_id');
    }

    public function supervisor(): BelongsTo
    {
        return $this->belongsTo(IntakePartySupervisor::class, 'supervisor_id');
    }
}
