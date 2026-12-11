<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Models;

use App\Models\User;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Models\StarlinkOperationEvent;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A payment the supplier owes because a line was reactivated after its payment
 * date — see the migration for the whole model.
 *
 * Not a supplier handoff: no customer request is handed anywhere, nothing here
 * is waited on by one, and completing it changes no request.
 *
 * @property int $id
 * @property int|null $starlink_account_id
 * @property string $account_number
 * @property int $starlink_operation_event_id
 * @property string $evidence performed|observed
 * @property string $confirmation verified_read_back|provider_sync|provider_observation
 * @property int|null $confirming_event_id
 * @property string|null $confirming_sync_operation_id
 * @property int|null $performed_by_user_id
 * @property int|null $observed_by_user_id
 * @property Carbon $reactivated_at
 * @property Carbon $reactivated_on
 * @property Carbon $payment_due_date
 * @property string $business_timezone
 * @property int|null $submission_id
 * @property string $origin linked|none|ambiguous
 * @property string $status open|completed
 * @property string $action_token_hash
 * @property Carbon|null $completed_at
 * @property int|null $completed_by_user_id
 */
final class ReactivationPaymentFollowUp extends Model
{
    public const STATUS_OPEN = 'open';

    public const STATUS_COMPLETED = 'completed';

    /** A reactivation LEVANT recorded, with its performer. */
    public const EVIDENCE_PERFORMED = 'performed';

    /** A reactivation a sync found that nobody in LEVANT did: an observer, no performer. */
    public const EVIDENCE_OBSERVED = 'observed';

    /** The Extension read the line back active after its own write. */
    public const CONFIRMED_BY_READ_BACK = 'verified_read_back';

    /** A later live sync of the same operation read the line active. */
    public const CONFIRMED_BY_SYNC = 'provider_sync';

    /** A live sync observed the line come back from a stop. */
    public const CONFIRMED_BY_OBSERVATION = 'provider_observation';

    /** Exactly one open reactivation request named the account. */
    public const ORIGIN_LINKED = 'linked';

    public const ORIGIN_NONE = 'none';

    /** Several did, so none was chosen. */
    public const ORIGIN_AMBIGUOUS = 'ambiguous';

    protected $table = 'intake_reactivation_payment_followups';

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'reactivated_at' => 'datetime',
            'reactivated_on' => 'date',
            'payment_due_date' => 'date',
            'completed_at' => 'datetime',
        ];
    }

    public function isOpen(): bool
    {
        return $this->status === self::STATUS_OPEN;
    }

    /** @return BelongsTo<StarlinkAccount, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(StarlinkAccount::class, 'starlink_account_id');
    }

    /** @return BelongsTo<StarlinkOperationEvent, $this> */
    public function evidenceEvent(): BelongsTo
    {
        return $this->belongsTo(StarlinkOperationEvent::class, 'starlink_operation_event_id');
    }

    /** @return BelongsTo<IntakeSubmission, $this> */
    public function submission(): BelongsTo
    {
        return $this->belongsTo(IntakeSubmission::class, 'submission_id');
    }

    /** @return BelongsTo<User, $this> */
    public function completedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'completed_by_user_id');
    }

    /** @return HasMany<ReactivationPaymentFollowUpDelivery, $this> */
    public function deliveries(): HasMany
    {
        return $this->hasMany(ReactivationPaymentFollowUpDelivery::class, 'followup_id');
    }
}
