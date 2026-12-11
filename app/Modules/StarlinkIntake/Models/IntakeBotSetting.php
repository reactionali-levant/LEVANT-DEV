<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class IntakeBotSetting extends Model
{
    public const SINGLETON_ID = 1;

    public $incrementing = false;

    protected $keyType = 'int';

    protected $guarded = ['id', 'activation_group_chat_id', 'activation_group_topic_id', 'billing_group_chat_id', 'billing_group_topic_id', 'data_entry_group_topic_id', 'hermes_autonomous_enabled', 'updated_by_user_id'];

    protected function casts(): array
    {
        return [
            'activation_group_topic_id' => 'integer',
            'data_entry_group_topic_id' => 'integer',
            'billing_group_topic_id' => 'integer',
            'hermes_autonomous_enabled' => 'boolean',
        ];
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by_user_id');
    }
}
