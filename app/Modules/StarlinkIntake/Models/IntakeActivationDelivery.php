<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Models;

use App\Modules\StarlinkIntake\Enums\ActivationDeliveryStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class IntakeActivationDelivery extends Model
{
    protected $fillable = [
        'activation_job_id', 'destination', 'telegram_chat_id', 'telegram_topic_id',
        'telegram_message_id', 'status', 'attempt_count', 'last_attempt_at', 'error_code',
    ];

    protected function casts(): array
    {
        return [
            'status' => ActivationDeliveryStatus::class,
            'telegram_topic_id' => 'integer',
            'telegram_message_id' => 'integer',
            'attempt_count' => 'integer',
            'last_attempt_at' => 'datetime',
        ];
    }

    public function job(): BelongsTo
    {
        return $this->belongsTo(IntakeActivationJob::class, 'activation_job_id');
    }
}
