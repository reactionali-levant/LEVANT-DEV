<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Models;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\StarlinkIntake\Enums\ActivationStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string|null $reference
 * @property string $command
 * @property string $identifier_type
 * @property string $identifier_value
 * @property string $holder_name
 * @property string|null $customer_party
 * @property string $device_type
 * @property string $sender_telegram_id
 * @property string|null $sender_label
 * @property string|null $sender_username
 * @property int $command_revision how many times the request type was converted; the Operator's buttons carry it
 * @property int|null $confirmation_telegram_message_id the requester-facing confirmation message — the reply anchor for later status updates; service-written via forceFill, never fillable
 * @property int|null $created_by_user_id
 * @property int|null $owner_operator_id
 * @property int|null $party_id
 * @property string $status
 * @property string $approval_status
 * @property Carbon|null $approval_requested_at
 * @property Carbon|null $approved_at
 * @property int|null $approved_by_operator_id
 * @property int|null $approved_by_supervisor_id
 * @property Carbon|null $rejected_at
 * @property int|null $rejected_by_operator_id
 * @property int|null $rejected_by_supervisor_id
 * @property string|null $rejection_reason
 * @property string|null $note
 */
final class IntakeSubmission extends Model
{
    use Concerns\HasAccountHierarchy;
    use SoftDeletes;

    public const STATUS_PENDING = 'pending';

    /**
     * Request types that are never an Operator's work (owner, 2026-10-16).
     *
     * A New Activation goes from the Classification Supervisor's package
     * decision to the supplier and Billing (`ActivationWorkflowService`) and
     * on to Data Entry. No Operator owns it, is sent it, lists it or acts on
     * it; they used to receive it «for visibility» with copy buttons, which
     * read as work nobody was meant to do. Its history stays readable to
     * whoever could read it before — the requester, the Supervisor, the
     * administrators — and rows filed earlier keep their recorded owner as
     * history, but no Operator query counts them.
     */
    public const NOT_OPERATOR_WORK = ['new_activation'];

    public const STATUS_DONE = 'done';

    public const STATUS_NOT_DONE = 'not_done';

    public const APPROVAL_NOT_REQUIRED = 'not_required';

    public const APPROVAL_PENDING = 'pending';

    public const APPROVAL_APPROVED = 'approved';

    public const APPROVAL_REJECTED = 'rejected';

    public const APPROVAL_STATUSES = [self::APPROVAL_NOT_REQUIRED, self::APPROVAL_PENDING, self::APPROVAL_APPROVED, self::APPROVAL_REJECTED];

    public const PRIORITIES = ['critical', 'urgent', 'high', 'normal', 'low'];

    // Command-agnostic lifecycle. The human label is resolved per command at
    // display time (تم التفعيل / تم الحل / تم التغيير) — see IntakeMessageCatalog
    // and the SPA submissions page. Storing 'activated' for a fault would be a
    // forensic landmine in audit logs, so the stored value stays neutral.
    public const STATUSES = [self::STATUS_PENDING, self::STATUS_DONE, self::STATUS_NOT_DONE];

    protected $fillable = [
        'reference', 'command', 'identifier_type', 'identifier_value', 'holder_name', 'customer_party', 'device_type',
        'sender_telegram_id', 'sender_label', 'sender_username', 'owner_operator_id', 'party_id', 'status',
        'approval_status', 'priority', 'approval_requested_at', 'approved_at', 'approved_by_operator_id', 'approved_by_supervisor_id',
        'rejected_at', 'rejected_by_operator_id', 'rejected_by_supervisor_id', 'rejection_reason', 'note', 'requester_note', 'payload',
        'entity', 'distribution_place', 'package', 'party_name_snapshot',
        'classification_id', 'entity_id', 'distribution_place_id',
        'status_updated_by_user_id', 'status_updated_at', 'forwarded_at',
        // «رقم الكتاب»: the wizard's answer, carried by the attributes the
        // bot's legacy finish builds from `NewActivationData`.
        'book_number_status', 'book_number',
    ];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'command_revision' => 'integer',
            'approval_requested_at' => 'datetime',
            'approved_at' => 'datetime',
            'rejected_at' => 'datetime',
            'status_updated_at' => 'datetime',
            'forwarded_at' => 'datetime',
            'deleted_at' => 'datetime',
        ];
    }

    /**
     * The platform user who filed this request.
     *
     * `created_by_user_id` is deliberately absent from `$fillable`. It is the
     * canonical answer to "whose request is this", which `طلباتي` reads to
     * decide what one person may see — so it is written only by
     * SenderRequestSubmissionService through forceFill, after the identity has
     * been resolved, and by the attribution backfill through an explicit
     * update. Never from a payload.
     *
     * Null on every request filed before Phase 6, and on any historical row the
     * backfill could not resolve by an exact chat-id match.
     */
    public function createdByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    /**
     * The requests this person filed, from either surface — the rows «طلباتي»
     * shows them.
     *
     * Ownership is `created_by_user_id`, which both Telegram and the web now
     * write. During the attribution rollout a historical row may still be null,
     * so the scope also accepts one filed from a chat this exact user owns:
     * `users.telegram_chat_id` matched exactly against `sender_telegram_id`.
     * That is the same evidence the backfill uses, applied at read time for the
     * rows it has not reached yet — never a label, never a name.
     *
     * The empty-string guard matters. A web request from a sender with no
     * linked chat stores `''`, and without the guard every such row would match
     * every other such sender.
     *
     * One definition, because the Request Center and the dashboard both ask
     * it: two copies could disagree about whose request a row is.
     *
     * @param  Builder<IntakeSubmission>  $query
     * @return Builder<IntakeSubmission>
     */
    public function scopeFiledBy(Builder $query, User $user): Builder
    {
        $chatId = (string) ($user->telegram_chat_id ?? '');

        return $query->where(function (Builder $q) use ($user, $chatId): void {
            $q->where($q->qualifyColumn('created_by_user_id'), $user->getKey());
            if ($chatId !== '') {
                $q->orWhere(function (Builder $legacy) use ($chatId): void {
                    $legacy->whereNull($legacy->qualifyColumn('created_by_user_id'))
                        ->where($legacy->qualifyColumn('sender_telegram_id'), $chatId);
                });
            }
        });
    }

    /**
     * The delivery location this request names.
     *
     * Read only by «طلباتي», to show the owner the public code of the place
     * they chose. `distribution_place` (the text column) keeps the name as it
     * was at the time; this relation gives the current code.
     */
    public function distributionPlace(): BelongsTo
    {
        return $this->belongsTo(DistributionPlace::class, 'distribution_place_id');
    }

    /**
     * May an Operator act on this request right now — stage an outcome,
     * finish it, or convert it?
     *
     * Operator work at all (`NOT_OPERATOR_WORK`: never a New Activation),
     * pending, not waiting on (or refused by) a Classification Supervisor, and
     * not handed to the supplier. `approved` and `not_required` are named
     * positively, so an approval state added later is excluded until somebody
     * decides it belongs — the same reading `/mine` and the routing use. This
     * is the domain rule the Operator buttons, the completion transaction and
     * conversion all ask; hiding the buttons was never the gate.
     *
     * An active «إحالة للمورد» makes the request the supplier's until they
     * answer. It lives in its own table and never touches `status`,
     * `approval_status` or `command`, so it is asked here rather than encoded
     * in any of them.
     */
    public function isOperatorActionable(): bool
    {
        return self::isOperatorWork((string) $this->command)
            && $this->status === self::STATUS_PENDING
            && in_array($this->approval_status, [self::APPROVAL_NOT_REQUIRED, self::APPROVAL_APPROVED], true)
            && ! $this->hasActiveSupplierHandoff();
    }

    /** Is a request of this type ever an Operator's to own or act on? */
    public static function isOperatorWork(string $command): bool
    {
        return ! in_array($command, self::NOT_OPERATOR_WORK, true);
    }

    /**
     * Only request types an Operator works on — every Operator queue, count
     * and ownership reads through this, so a historical owner on a New
     * Activation never makes it anybody's work again.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeOperatorWork(Builder $query): Builder
    {
        return $query->whereNotIn($query->qualifyColumn('command'), self::NOT_OPERATOR_WORK);
    }

    /** Is the request with the supplier right now? */
    public function hasActiveSupplierHandoff(): bool
    {
        return IntakeSupplierHandoff::query()
            ->where('submission_id', $this->getKey())
            ->where('active_slot', 1)
            ->exists();
    }

    /**
     * The handoff the supplier holds right now, or null — read fresh, never
     * cached as a relation, because a card drawn from a stale answer carries
     * a withdraw button for a handoff that already ended.
     */
    public function currentSupplierHandoff(): ?IntakeSupplierHandoff
    {
        return IntakeSupplierHandoff::query()
            ->where('submission_id', $this->getKey())
            ->where('active_slot', 1)
            ->first();
    }

    /** Every time this request was handed to the supplier, newest first. */
    public function supplierHandoffs(): HasMany
    {
        return $this->hasMany(IntakeSupplierHandoff::class, 'submission_id')->orderByDesc('id');
    }

    /** Every time this request's type was changed, oldest first. */
    public function conversions(): HasMany
    {
        return $this->hasMany(IntakeSubmissionConversion::class, 'submission_id')->orderBy('revision');
    }

    /**
     * The conversion awaiting its Classification Supervisor, or null.
     *
     * A conversion is pending while it produced the CURRENT revision and the
     * request waits on a Supervisor. Deciding it always moves one of those in
     * the same transaction — an approval ends the wait, a rejection gives the
     * restored request a new revision — so no separate "decided?" test is
     * needed, and one would be a guard that can never fire. The one
     * definition: the approval transaction, the cards and the pages all ask
     * it, so "this approval is a conversion" cannot mean two things. It also
     * covers a gated conversion made under the earlier rule and still
     * waiting — rejecting that one restores the request too, rather than
     * closing it.
     */
    public function pendingConversion(): ?IntakeSubmissionConversion
    {
        $revision = (int) $this->command_revision;
        if ($revision === 0 || $this->status !== self::STATUS_PENDING || $this->approval_status !== self::APPROVAL_PENDING) {
            return null;
        }

        $conversion = IntakeSubmissionConversion::query()
            ->where('submission_id', $this->getKey())
            ->where('revision', $revision)
            ->first();

        if ($conversion === null || (string) $conversion->to_command !== (string) $this->command) {
            return null;
        }

        return $conversion;
    }

    /**
     * The type and data the REQUESTER knows this request by.
     *
     * While an Operator's conversion waits on the Classification Supervisor,
     * the row already carries the type it was converted to. The requester is
     * never told a conversion was proposed (WORKFLOWS § 9), and a rejection
     * puts the previous type back — so until a Supervisor approves it, every
     * requester-facing surface describes the request as it was before the
     * conversion: the pending conversion's own `from_command` and
     * `from_payload`. Once approved, the new type is simply the request's.
     *
     * Read by «طلباتي» (`RequestCenterProjector::forSender`) and the bot's
     * `/استعلام`, so the two can never name different types for one request.
     * Before this, «طلباتي» showed the Operator's new type — and the new
     * plan-change pair — on a request whose requester had been told nothing.
     *
     * @return array{command:string,payload:mixed}
     */
    public function requesterFacing(): array
    {
        $conversion = $this->pendingConversion();

        return $conversion === null
            ? ['command' => (string) $this->command, 'payload' => $this->payload]
            : ['command' => (string) $conversion->from_command, 'payload' => $conversion->from_payload];
    }

    public function ownerOperator(): BelongsTo
    {
        return $this->belongsTo(IntakeOperator::class, 'owner_operator_id');
    }

    public function classification(): BelongsTo
    {
        return $this->belongsTo(Classification::class);
    }

    public function party(): BelongsTo
    {
        return $this->belongsTo(IntakeParty::class, 'party_id');
    }

    public function approvedByOperator(): BelongsTo
    {
        return $this->belongsTo(IntakeOperator::class, 'approved_by_operator_id');
    }

    public function rejectedByOperator(): BelongsTo
    {
        return $this->belongsTo(IntakeOperator::class, 'rejected_by_operator_id');
    }

    public function approvedBySupervisor(): BelongsTo
    {
        return $this->belongsTo(IntakePartySupervisor::class, 'approved_by_supervisor_id');
    }

    public function rejectedBySupervisor(): BelongsTo
    {
        return $this->belongsTo(IntakePartySupervisor::class, 'rejected_by_supervisor_id');
    }

    public function activationJobs(): HasMany
    {
        return $this->hasMany(IntakeActivationJob::class, 'submission_id');
    }

    public function activeActivationJob(): HasOne
    {
        return $this->hasOne(IntakeActivationJob::class, 'submission_id')
            ->where('active_slot', 1)
            ->latestOfMany();
    }

    /** The attempt that activated this request's device, if one did. */
    public function activatedActivationJob(): HasOne
    {
        return $this->hasOne(IntakeActivationJob::class, 'submission_id')
            ->where('status', ActivationStatus::Activated->value)
            ->latestOfMany();
    }

    /**
     * Who moved the request to the status it holds — the recorded actor, and
     * only that. Null when nobody was recorded (an Operator with no linked
     * user, a historical row); never inferred from who owns the request.
     */
    public function statusUpdatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'status_updated_by_user_id');
    }

    public function entityName(): ?string
    {
        return $this->entity ?: $this->customer_party;
    }

    /** @return array{classification:?string,entity:?string,distribution_place:?string} */
    protected function legacyHierarchyText(): array
    {
        return [
            'classification' => $this->party_name_snapshot,
            'entity' => $this->entityName(),
            'distribution_place' => $this->distribution_place,
        ];
    }
}
