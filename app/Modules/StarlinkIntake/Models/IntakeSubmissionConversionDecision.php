<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The Classification Supervisor's decision on one conversion.
 *
 * Append-only and one per conversion (`UNIQUE conversion_id`): written in the
 * approval or rejection transaction, never updated. A rejection carries the
 * revision the restored request was given, which is how a revision above 0
 * with no conversion row of its own stays explained.
 *
 * @property int $id
 * @property int $conversion_id
 * @property string $decision
 * @property int|null $decided_by_supervisor_id
 * @property int|null $decided_by_user_id
 * @property string|null $reason
 * @property int|null $restored_revision
 */
final class IntakeSubmissionConversionDecision extends Model
{
    public const UPDATED_AT = null;

    public const APPROVED = 'approved';

    public const REJECTED = 'rejected';

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'restored_revision' => 'integer',
            'created_at' => 'datetime',
        ];
    }

    public function conversion(): BelongsTo
    {
        return $this->belongsTo(IntakeSubmissionConversion::class, 'conversion_id');
    }

    public function supervisor(): BelongsTo
    {
        return $this->belongsTo(IntakePartySupervisor::class, 'decided_by_supervisor_id');
    }

    public function decidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by_user_id');
    }
}
