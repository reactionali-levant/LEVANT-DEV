<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Models;

use App\Modules\StarlinkIntake\Enums\ActivationDeliveryStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class IntakeActivationCompletionDelivery extends Model
{
    protected $fillable = ['activation_job_id', 'event', 'status', 'attempt_count', 'last_attempt_at', 'telegram_message_id', 'error_code'];

    protected function casts(): array
    {
        return [
            'status' => ActivationDeliveryStatus::class,
            'attempt_count' => 'integer',
            'last_attempt_at' => 'datetime',
            'telegram_message_id' => 'integer',
        ];
    }

    public function job(): BelongsTo
    {
        return $this->belongsTo(IntakeActivationJob::class, 'activation_job_id');
    }
}
