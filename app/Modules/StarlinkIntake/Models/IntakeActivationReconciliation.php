<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class IntakeActivationReconciliation extends Model
{
    protected $guarded = ['id', 'activation_delivery_id', 'completion_delivery_id', 'actor_user_id', 'previous_status', 'decision', 'telegram_message_id', 'evidence_note', 'reconciled_at'];

    protected function casts(): array
    {
        return ['telegram_message_id' => 'integer', 'reconciled_at' => 'datetime'];
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_user_id');
    }
}
