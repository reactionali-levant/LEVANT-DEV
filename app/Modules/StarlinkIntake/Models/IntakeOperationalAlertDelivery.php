<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class IntakeOperationalAlertDelivery extends Model
{
    protected $fillable = [
        'event_key', 'alert_type', 'submission_id', 'bot_admin_id', 'status',
        'attempted_at', 'sent_at', 'error_code',
    ];

    protected function casts(): array
    {
        return [
            'attempted_at' => 'datetime',
            'sent_at' => 'datetime',
        ];
    }

    public function submission(): BelongsTo
    {
        return $this->belongsTo(IntakeSubmission::class, 'submission_id');
    }

    public function botAdmin(): BelongsTo
    {
        return $this->belongsTo(IntakeBotAdmin::class, 'bot_admin_id');
    }
}
