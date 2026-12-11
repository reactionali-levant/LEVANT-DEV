<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Models;

use Illuminate\Database\Eloquent\Model;

final class IntakeBotAdmin extends Model
{
    protected $fillable = [
        'telegram_id',
        'name',
        'is_active',
        'can_receive_unauthorized',
        'can_receive_operational_alerts',
        'can_manage_senders',
        'can_manage_operators',
        'can_manage_parties',
        'can_manage_groups',
        'added_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'can_receive_unauthorized' => 'boolean',
            'can_receive_operational_alerts' => 'boolean',
            'can_manage_senders' => 'boolean',
            'can_manage_operators' => 'boolean',
            'can_manage_parties' => 'boolean',
            'can_manage_groups' => 'boolean',
        ];
    }
}
