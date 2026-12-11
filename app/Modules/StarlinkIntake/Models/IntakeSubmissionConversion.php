<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * One conversion of a request from one type to another, and why.
 *
 * Immutable: written once by `RequestConversionService` inside the conversion
 * transaction and never updated. `from_payload` is what the request carried
 * before — the original «المشكلة» of a fault — so converting it into the data
 * shape the new type needs loses nothing; `from_approval` is who had approved
 * it, so a rejected conversion can put the request back exactly as it was.
 *
 * Since 2026-09-29 every conversion is itself approved by the Classification
 * Supervisor (`requires_approval`); the decision is a separate append-only
 * row (`decision()`), so this one never changes.
 *
 * @property int $id
 * @property int $submission_id
 * @property int $revision
 * @property string $from_command
 * @property string $to_command
 * @property array<string,mixed>|null $from_payload
 * @property string $previous_approval_status
 * @property string $new_approval_status
 * @property array<string,mixed>|null $from_approval
 * @property bool $requires_approval
 * @property string $reason
 * @property int|null $converted_by_user_id
 * @property int|null $converted_by_operator_id
 */
final class IntakeSubmissionConversion extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'from_payload' => 'array',
            'from_approval' => 'array',
            'requires_approval' => 'boolean',
            'revision' => 'integer',
            'created_at' => 'datetime',
        ];
    }

    public function submission(): BelongsTo
    {
        return $this->belongsTo(IntakeSubmission::class, 'submission_id');
    }

    public function convertedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'converted_by_user_id');
    }

    public function convertedByOperator(): BelongsTo
    {
        return $this->belongsTo(IntakeOperator::class, 'converted_by_operator_id');
    }

    /** The Supervisor's decision on this conversion, once there is one. */
    public function decision(): HasOne
    {
        return $this->hasOne(IntakeSubmissionConversionDecision::class, 'conversion_id');
    }
}
