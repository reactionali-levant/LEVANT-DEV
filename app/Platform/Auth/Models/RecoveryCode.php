<?php

declare(strict_types=1);

namespace App\Platform\Auth\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int                 $id
 * @property int                 $user_id
 * @property string              $code_hash
 * @property \Carbon\Carbon|null $used_at
 */
class RecoveryCode extends Model
{
    protected $fillable = ['user_id', 'code_hash', 'used_at'];

    protected function casts(): array
    {
        return ['used_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Stable hash of the plaintext recovery code. We only ever store this;
     * the plaintext is shown to the user once at enrolment / regeneration.
     */
    public static function hashCode(string $plain): string
    {
        return hash('sha256', mb_strtolower(str_replace('-', '', trim($plain))));
    }
}
