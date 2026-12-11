<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property string $name
 * @property string $telegram_chat_id
 * @property int|null $thread_new_activation
 * @property int|null $thread_fault
 * @property int|null $thread_password_change
 * @property int|null $thread_violations
 * @property bool $is_active
 * @property int|null $added_by_user_id
 */
final class IntakeGroup extends Model
{
    protected $fillable = [
        'name',
        'telegram_chat_id',
        'thread_new_activation',
        'thread_fault',
        'thread_password_change',
        'thread_violations',
        'is_active',
        'added_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'thread_new_activation' => 'integer',
            'thread_fault' => 'integer',
            'thread_password_change' => 'integer',
            'thread_violations' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    public function parties(): HasMany
    {
        return $this->hasMany(IntakeParty::class, 'group_id');
    }
}
