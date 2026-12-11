<?php

declare(strict_types=1);

namespace App\Platform\Audit;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Read-only friendly: writes always go through AuditLogger so the metadata
 * sanitization runs.
 *
 * @property int                    $id
 * @property \Carbon\CarbonImmutable $occurred_at
 * @property int|null               $actor_user_id
 * @property string|null            $actor_session_id
 * @property string|null            $actor_ip
 * @property string|null            $actor_user_agent
 * @property string                 $module
 * @property string                 $action
 * @property string                 $result
 * @property string|null            $target_type
 * @property string|null            $target_id
 * @property array<string,mixed>|null $metadata
 */
class AuditEvent extends Model
{
    public const RESULT_SUCCESS = 'success';
    public const RESULT_DENIED  = 'denied';
    public const RESULT_ERROR   = 'error';

    protected $fillable = [
        'occurred_at',
        'actor_user_id',
        'actor_session_id',
        'actor_ip',
        'actor_user_agent',
        'module',
        'action',
        'result',
        'target_type',
        'target_id',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'occurred_at' => 'immutable_datetime',
            'metadata'    => 'array',
        ];
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_user_id');
    }
}
