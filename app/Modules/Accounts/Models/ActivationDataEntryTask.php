<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Models;

use App\Models\User;
use App\Modules\StarlinkIntake\Models\IntakeActivationJob;
use App\Modules\StarlinkIntake\Models\IntakePlanChangeExecution;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\Lifecycle\RequestLifecycleEffect;
use App\Modules\StarlinkIntake\Services\PlanChange\PlanChangeIntent;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One account waiting for its provider details.
 *
 * Created when an activation completes, finished when somebody enters what the
 * provider sent back. Between those two moments it is the only record that the
 * work is outstanding.
 *
 * Nothing is fillable. Both transitions — created by the activation service,
 * completed by the data-entry service — are decisions those services make
 * inside a transaction, and a mass-assignable `status` would let any caller
 * mark work done without doing it.
 */
final class ActivationDataEntryTask extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_COMPLETED = 'completed';

    /**
     * Made stale by a newer Starlink reading: a stop's item once a clean live
     * sync reads the line active, a reactivation's once one reads it
     * suspended. Nobody should do it and nobody did; it left the queue with
     * the reason and the sync that decided it. Never a new activation's.
     */
    public const STATUS_SUPERSEDED = 'superseded';

    /** A stop's follow-up, superseded because Starlink reads the line active. */
    public const SUPERSEDED_PROVIDER_ACTIVE = 'provider_reports_active';

    /**
     * A reactivation's follow-up, superseded because Starlink reads the line
     * stopped — paused or ended. A suspension writes no status, so it never
     * supersedes one (2026-11-15); the stored value keeps its old name.
     */
    public const SUPERSEDED_PROVIDER_SUSPENDED = 'provider_reports_suspended';

    /**
     * Which lifecycle event produced this item.
     *
     * Stored, never inferred. Stop and temporary stop leave the account at the
     * SAME service status, so nothing about the resulting account can tell them
     * apart afterwards — and the web page and the Telegram message both have to
     * name the operation. Reading it back out of display text would be guessing
     * at a fact the row could simply have carried.
     *
     * `new_activation` is the default at the database, which is what labels
     * every row written before the queue held anything else.
     */
    public const OPERATION_NEW_ACTIVATION = 'new_activation';

    /**
     * «تغيير الباقة»: queued by verified provider evidence or by the
     * authorized manual completion (2026-10-24), once per request. The source
     * stays explicit: execution-backed evidence or an immutable completion
     * snapshot, never a service-status change or a fabricated execution.
     */
    public const OPERATION_PLAN_CHANGE = 'plan_change';

    public const PLAN_CHANGE_SOURCE_PROVIDER_VERIFICATION = 'provider_verification';

    public const PLAN_CHANGE_SOURCE_MANUAL_COMPLETION = 'manual_completion';

    /** @var list<string> */
    public const OPERATIONS = [
        self::OPERATION_NEW_ACTIVATION,
        RequestLifecycleEffect::OPERATION_STOP,
        RequestLifecycleEffect::OPERATION_TEMPORARY_STOP,
        RequestLifecycleEffect::OPERATION_REACTIVATION,
        self::OPERATION_PLAN_CHANGE,
    ];

    protected $table = 'activation_data_entry_tasks';

    /** @var list<string> */
    protected $fillable = [];

    protected function casts(): array
    {
        return [
            'completed_at' => 'datetime',
            'superseded_at' => 'datetime',
            'notice_message_id' => 'integer',
            'plan_change_completion' => 'array',
        ];
    }

    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }

    /** @return BelongsTo<StarlinkAccount, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(StarlinkAccount::class, 'starlink_account_id');
    }

    /**
     * The activation this came from, or null for a lifecycle task.
     *
     * A stop has no activation job — the request was never an activation — so
     * the column is nullable and this relation is genuinely optional. Callers
     * that need "which request" should read `submission()`, which every task
     * created since the queue was generalised carries.
     *
     * @return BelongsTo<IntakeActivationJob, $this>
     */
    public function activationJob(): BelongsTo
    {
        return $this->belongsTo(IntakeActivationJob::class, 'activation_job_id');
    }

    /**
     * The request this came from.
     *
     * Null on activation tasks written before the queue was generalised; those
     * reach their submission through `activationJob->submission` instead.
     *
     * @return BelongsTo<IntakeSubmission, $this>
     */
    public function submission(): BelongsTo
    {
        return $this->belongsTo(IntakeSubmission::class, 'submission_id');
    }

    /**
     * The verified provider change a «تغيير الباقة» item came from; null on
     * a manual-completion item and on every other operation.
     *
     * @return BelongsTo<IntakePlanChangeExecution, $this>
     */
    public function planChangeExecution(): BelongsTo
    {
        return $this->belongsTo(IntakePlanChangeExecution::class, 'plan_change_execution_id');
    }

    /** The server-captured manual pair, never the account's current package. */
    public function manualPlanChangeIntent(): ?PlanChangeIntent
    {
        $completion = $this->plan_change_completion;
        if ($this->operation !== self::OPERATION_PLAN_CHANGE
            || ! is_array($completion)
            || ($completion['source'] ?? null) !== self::PLAN_CHANGE_SOURCE_MANUAL_COMPLETION) {
            return null;
        }

        return PlanChangeIntent::fromPayload($completion);
    }

    /** @return array<string,int|string>|null */
    public function planChangeDetails(): ?array
    {
        if ($this->operation !== self::OPERATION_PLAN_CHANGE) {
            return null;
        }

        $execution = $this->planChangeExecution;
        if ($execution !== null) {
            $intent = PlanChangeIntent::fromPayload($execution->intent_snapshot);
            if ($intent !== null) {
                return $intent->payload() + ['source' => self::PLAN_CHANGE_SOURCE_PROVIDER_VERIFICATION];
            }

            return [
                'current_package' => (string) $execution->current_package,
                'target_package' => (string) $execution->target_package,
                'source' => self::PLAN_CHANGE_SOURCE_PROVIDER_VERIFICATION,
            ];
        }

        $intent = $this->manualPlanChangeIntent();

        return $intent === null ? null : $intent->payload() + [
            'source' => self::PLAN_CHANGE_SOURCE_MANUAL_COMPLETION,
        ];
    }

    public function isSuperseded(): bool
    {
        return $this->status === self::STATUS_SUPERSEDED;
    }

    /** @return BelongsTo<User, $this> who ran the sync that superseded it */
    public function supersededBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'superseded_by_user_id');
    }

    /** @return BelongsTo<ProviderSyncRun, $this> */
    public function supersededBySyncRun(): BelongsTo
    {
        return $this->belongsTo(ProviderSyncRun::class, 'superseded_by_sync_run_id');
    }

    public function isNewActivation(): bool
    {
        return $this->operation === self::OPERATION_NEW_ACTIVATION;
    }

    /** @return BelongsTo<User, $this> */
    public function completedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'completed_by_user_id');
    }
}
