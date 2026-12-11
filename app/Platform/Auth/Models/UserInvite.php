<?php

declare(strict_types=1);

namespace App\Platform\Auth\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int                  $id
 * @property string               $email
 * @property string               $name
 * @property string               $role
 * @property string               $token_hash
 * @property int                  $invited_by_user_id
 * @property \Carbon\Carbon       $expires_at
 * @property \Carbon\Carbon|null  $accepted_at
 * @property int|null             $accepted_user_id
 */
class UserInvite extends Model
{
    protected $fillable = [
        'email',
        'name',
        'role',
        'telegram_chat_id',
        'token_hash',
        'invited_by_user_id',
        'expires_at',
        'accepted_at',
        'accepted_user_id',
    ];

    protected function casts(): array
    {
        return [
            'expires_at'   => 'datetime',
            'accepted_at' => 'datetime',
        ];
    }

    public function isUsable(): bool
    {
        return $this->accepted_at === null && $this->expires_at->isFuture();
    }

    public function inviter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'invited_by_user_id');
    }

    public static function hashToken(string $plain): string
    {
        return hash('sha256', $plain);
    }
}
