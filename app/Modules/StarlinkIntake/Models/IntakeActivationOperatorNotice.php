<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Models;

use App\Modules\StarlinkIntake\Enums\ActivationDeliveryStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One informational Telegram notice once owed to one Operator about one
 * activation attempt — see the migration for the delivery states and why
 * `uncertain` is never re-sent. History only since 2026-10-17: New Activation
 * is not Operator work, nothing plans a row, and the recovery retires an
 * outstanding one as `superseded` (`ActivationOperatorNoticeService`).
 *
 * @property int $id
 * @property int $activation_job_id
 * @property int $operator_id
 * @property string $kind
 * @property string $status
 * @property int $attempt_count
 * @property Carbon|null $last_attempt_at
 * @property int|null $telegram_message_id
 * @property string|null $error_code
 */
final class IntakeActivationOperatorNotice extends Model
{
    public const KIND_ROLLOVER_REPLACED = 'rollover_replaced';

    public const KIND_ROLLOVER_WAITING = 'rollover_waiting';

    public const KIND_KNOWN_SERIAL_HOLD = 'known_serial_hold';

    /**
     * Not sent: the Operator was no longer owed it when the send came round
     * (`recipient_not_owed`), or Operators stopped being told at all
     * (`not_operator_work`).
     */
    public const STATUS_SUPERSEDED = 'superseded';

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'attempt_count' => 'integer',
            'last_attempt_at' => 'datetime',
            'telegram_message_id' => 'integer',
        ];
    }

    public function job(): BelongsTo
    {
        return $this->belongsTo(IntakeActivationJob::class, 'activation_job_id');
    }

    public function operator(): BelongsTo
    {
        return $this->belongsTo(IntakeOperator::class, 'operator_id');
    }

    /** One of the delivery statuses, `superseded` included. */
    public function isStatus(ActivationDeliveryStatus|string $status): bool
    {
        return $this->status === ($status instanceof ActivationDeliveryStatus ? $status->value : $status);
    }
}
