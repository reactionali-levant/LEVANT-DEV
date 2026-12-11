<?php

declare(strict_types=1);

namespace App\Modules\StarlinkHelper\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int          $id
 * @property int          $user_id
 * @property string       $pattern              raw pattern as the admin entered it
 * @property string       $pattern_lc           lowercased copy used for matching
 * @property bool         $is_wildcard
 * @property int|null     $granted_by_user_id
 * @property string|null  $granted_ip
 */
class UserStarlinkAccount extends Model
{
    protected $fillable = [
        'user_id',
        'pattern',
        'pattern_lc',
        'is_wildcard',
        'granted_by_user_id',
        'granted_ip',
    ];

    protected function casts(): array
    {
        return [
            'is_wildcard' => 'boolean',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function grantedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'granted_by_user_id');
    }
}
