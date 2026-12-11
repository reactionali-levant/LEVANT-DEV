<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Models;

use App\Models\User;
use App\Modules\StarlinkIntake\Enums\FailurePromptStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class IntakeActivationFailurePrompt extends Model
{
    protected $fillable = [
        'activation_job_id', 'billing_user_id', 'telegram_user_id',
        'telegram_message_id', 'status', 'expires_at',
    ];

    protected static function booted(): void
    {
        self::saving(function (self $prompt): void {
            $status = $prompt->status instanceof FailurePromptStatus
                ? $prompt->status
                : FailurePromptStatus::from((string) $prompt->status);
            $prompt->active_slot = $status->activeSlot();
        });
    }

    protected function casts(): array
    {
        return [
            'status' => FailurePromptStatus::class,
            'active_slot' => 'integer',
            'telegram_message_id' => 'integer',
            'expires_at' => 'datetime',
        ];
    }

    public function job(): BelongsTo
    {
        return $this->belongsTo(IntakeActivationJob::class, 'activation_job_id');
    }

    public function billingUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'billing_user_id');
    }
}
