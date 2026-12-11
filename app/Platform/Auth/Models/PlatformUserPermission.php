<?php

declare(strict_types=1);

namespace App\Platform\Auth\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One person's own statement about one permission: `effect` is `allow` or
 * `deny`, and no row means "inherit the role". Every column is guarded — the
 * row is written only by `PlatformPermissionService` and
 * `UserPermissionOverrideService`, which decide precedence and audit it.
 *
 * @property string $effect
 */
final class PlatformUserPermission extends Model
{
    protected $guarded = ['id', 'user_id', 'permission_id', 'effect', 'granted_by_user_id', 'granted_at'];

    protected function casts(): array
    {
        return ['granted_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function permission(): BelongsTo
    {
        return $this->belongsTo(PlatformPermission::class, 'permission_id');
    }

    public function grantedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'granted_by_user_id');
    }
}
