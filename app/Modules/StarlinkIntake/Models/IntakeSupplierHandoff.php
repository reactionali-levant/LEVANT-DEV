<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One «إحالة للمورد»: an existing request handed to the supplier for one
 * question — see the migration for the one-active and one-open-note rules.
 *
 * Every column is service-written through `forceFill`; nothing is mass
 * assignable.
 *
 * @property int $id
 * @property int $submission_id
 * @property int $command_revision
 * @property string $reason_code
 * @property string|null $reason_text
 * @property string $status
 * @property int|null $active_slot
 * @property int|null $requested_by_user_id
 * @property int|null $requested_by_operator_id
 * @property string $action_token_hash
 * @property int|null $decided_by_user_id who ended it: the supplier who answered, or the Operator who withdrew
 * @property Carbon|null $decided_at when it ended, either way
 * @property string|null $outcome_note
 * @property string|null $completion_outcome what a «✅» did to the request — see the COMPLETION_* constants
 * @property int|null $note_prompt_user_id
 * @property string|null $note_prompt_chat_id
 * @property int|null $note_prompt_open
 * @property string|null $note_prompt_state
 * @property Carbon|null $note_prompt_expires_at
 */
final class IntakeSupplierHandoff extends Model
{
    public const REASON_PAYMENT_DUE = 'payment_due';

    public const REASON_OTHER = 'other';

    public const REASONS = [self::REASON_PAYMENT_DUE, self::REASON_OTHER];

    public const STATUS_ACTIVE = 'active';

    /**
     * The supplier answered yes: paid, or solved — which finishes the request
     * too, unless `completion_outcome` says why it could not.
     */
    public const STATUS_RESOLVED = 'resolved';

    /** The supplier answered no, with a note. */
    public const STATUS_UNRESOLVED = 'unresolved';

    /**
     * The request's own Operator withdrew the question — the sub-task only;
     * the request is untouched. `decided_by_user_id` is then that Operator.
     */
    public const STATUS_CANCELLED = 'cancelled';

    /** The «✅» finished the request `done`. */
    public const COMPLETION_REQUEST_COMPLETED = 'request_completed';

    /** The «✅» could not finish it: no account carries the request's number. */
    public const COMPLETION_ACCOUNT_NOT_MATCHED = 'account_not_matched';

    /** The «✅» could not finish it: an Operator's outcome is already staged. */
    public const COMPLETION_DRAFT_STAGED = 'draft_staged';

    /** The «✅» could not finish it: the request is not one anybody may complete. */
    public const COMPLETION_NOT_ACTIONABLE = 'not_actionable';

    /** The request had already finished some other way; nothing was owed. */
    public const COMPLETION_REQUEST_NOT_OPEN = 'request_not_open';

    /** The outcomes that leave the request pending and hand it back to its Operator. */
    public const COMPLETION_RETURNED = [
        self::COMPLETION_ACCOUNT_NOT_MATCHED,
        self::COMPLETION_DRAFT_STAGED,
        self::COMPLETION_NOT_ACTIONABLE,
    ];

    public const PROMPT_SENDING = 'sending';

    public const PROMPT_AWAITING = 'awaiting';

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'command_revision' => 'integer',
            'active_slot' => 'integer',
            'decided_at' => 'datetime',
            'note_prompt_open' => 'integer',
            'note_prompt_expires_at' => 'datetime',
        ];
    }

    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }

    /** Did the supplier's «✅» finish the request? */
    public function completedRequest(): bool
    {
        return $this->status === self::STATUS_RESOLVED && $this->completion_outcome === self::COMPLETION_REQUEST_COMPLETED;
    }

    /** Did the supplier's «✅» leave the request with its Operator, for them to finish? */
    public function returnedToOperator(): bool
    {
        return $this->status === self::STATUS_RESOLVED && in_array($this->completion_outcome, self::COMPLETION_RETURNED, true);
    }

    public function submission(): BelongsTo
    {
        return $this->belongsTo(IntakeSubmission::class, 'submission_id');
    }

    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by_user_id');
    }

    public function decidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by_user_id');
    }

    public function deliveries(): HasMany
    {
        return $this->hasMany(IntakeSupplierHandoffDelivery::class, 'handoff_id');
    }
}
