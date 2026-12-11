<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services;

use App\Models\User;
use App\Modules\Accounts\ValueObjects\SerialNumber;
use App\Modules\StarlinkIntake\Data\ActivationRecoveryResult;
use App\Modules\StarlinkIntake\Enums\ActivationDeliveryStatus;
use App\Modules\StarlinkIntake\Enums\ActivationOperationalAlertType;
use App\Modules\StarlinkIntake\Enums\ActivationStatus;
use App\Modules\StarlinkIntake\Enums\FailurePromptStatus;
use App\Modules\StarlinkIntake\Models\IntakeActivationAction;
use App\Modules\StarlinkIntake\Models\IntakeActivationCompletionDelivery;
use App\Modules\StarlinkIntake\Models\IntakeActivationDelivery;
use App\Modules\StarlinkIntake\Models\IntakeActivationFailurePrompt;
use App\Modules\StarlinkIntake\Models\IntakeActivationJob;
use App\Modules\StarlinkIntake\Models\IntakeActivationOperatorNotice;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Platform\Audit\AuditLogger;
use App\Platform\Auth\Services\PlatformPermissionService;
use Illuminate\Support\Facades\DB;
use Throwable;

final readonly class ActivationRecoveryService
{
    public function __construct(
        private ActivationWorkflowGate $gate,
        private ActivationSerialResolver $serials,
        private ActivationDispatchService $dispatch,
        private ActivationCompletionNotifier $completion,
        private ActivationOperationalNotifier $alerts,
        private ActivationOperatorNoticeService $operatorNotices,
        private PlatformPermissionService $permissions,
        private AuditLogger $audit,
    ) {}

    public function recoverWaiting(int $jobId, bool $dryRun = false, ?User $actor = null): ActivationRecoveryResult
    {
        if (! $this->gate->enabled() && ! $dryRun) {
            return new ActivationRecoveryResult('disabled', $jobId);
        }
        if ($dryRun) {
            $eligible = IntakeActivationJob::whereKey($jobId)->where('status', ActivationStatus::WaitingForAccount->value)
                ->where('active_slot', 1)->whereNull('starlink_account_id')->exists();

            return new ActivationRecoveryResult($eligible ? 'would_attempt' : 'not_eligible', $jobId);
        }

        $account = DB::transaction(function () use ($jobId, $actor) {
            $this->authorizeManualLocked($actor, $jobId);
            $job = IntakeActivationJob::query()->lockForUpdate()->find($jobId);
            if ($job === null || $job->status !== ActivationStatus::WaitingForAccount
                || $job->active_slot !== 1 || $job->starlink_account_id !== null) {
                return null;
            }
            $submission = IntakeSubmission::query()->lockForUpdate()->find($job->submission_id);
            if ($submission === null || $submission->status !== IntakeSubmission::STATUS_PENDING
                || $job->classification === null || $job->entity === '' || $job->distribution_place === '') {
                return null;
            }

            /*
             * V2 drain support: no NEW approval parks a job in
             * `waiting_for_account` (an empty pool refuses instead). Two kinds
             * reach here: jobs that predate the cutover, and the next attempt
             * of a request whose account was blocked as «الايميل مستخدم» while
             * the pool was empty (`ActivationRolloverService`) — the request
             * was approved and must not be refused for LEVANT's stock. Both
             * bind through the same serial decision table every approval uses
             * — one selection path, not a preserved second allocator. A UT-era
             * identifier cannot resolve and stays for the operator to close.
             */
            $serial = SerialNumber::tryFrom($job->identifier_value);
            if ($serial === null) {
                return null;
            }

            $resolution = $this->serials->resolve(
                $serial,
                $job->device_type,
                $job->classification_id,
                $job->entity_id,
                forUpdate: true,
                ignoreJobId: $job->id,
            );
            $account = $resolution->account;
            if ($account === null || $account->device_type === null) {
                return null;
            }

            $job->forceFill([
                'starlink_account_id' => $account->id,
                'status' => ActivationStatus::Pending,
                // Case A binds the serial's own account; its device type is
                // the physical truth, same rule as the approval path.
                'device_type' => $account->device_type,
            ])->save();

            return $account;
        }, 3);

        $job = IntakeActivationJob::with('submission')->find($jobId);
        if ($account === null || $job === null) {
            if ($job?->submission !== null && $job->created_at?->lte(now()->subMinutes((int) config('starlink_intake.activation_workflow.recovery.inventory_shortage_alert_after_minutes', 30)))) {
                $this->alerts->notify(ActivationOperationalAlertType::WaitingForAccount, $job->submission, $job);
            }

            return new ActivationRecoveryResult('inventory_unavailable', $jobId);
        }

        $this->audit->success('starlink-intake', 'intake.activation.waiting_account_recovered', null, [
            'activation_job_id' => $jobId,
            'starlink_account_id' => $account->id,
        ]);
        $this->dispatch->dispatch($job);

        return new ActivationRecoveryResult('allocated_and_dispatched', $jobId, true, true);
    }

    public function retryDispatch(int $jobId, string $destination, bool $dryRun = false, ?User $actor = null): ActivationRecoveryResult
    {
        if (! $this->gate->enabled() && ! $dryRun) {
            return new ActivationRecoveryResult('disabled', $jobId);
        }
        $delivery = IntakeActivationDelivery::where('activation_job_id', $jobId)->where('destination', $destination)->first();
        if ($delivery === null || ! in_array($delivery->status, [ActivationDeliveryStatus::Failed, ActivationDeliveryStatus::Pending], true)) {
            return new ActivationRecoveryResult('not_eligible', $jobId);
        }
        if ($actor !== null && $delivery->status !== ActivationDeliveryStatus::Failed) {
            return new ActivationRecoveryResult('state_conflict', $jobId);
        }
        if ($dryRun) {
            return new ActivationRecoveryResult('would_retry', $jobId);
        }
        if ($actor !== null) {
            $claimed = DB::transaction(function () use ($actor, $delivery, $jobId): bool {
                $this->authorizeManualLocked($actor, $jobId);
                $locked = IntakeActivationDelivery::query()->lockForUpdate()->find($delivery->id);
                if ($locked === null || $locked->status !== ActivationDeliveryStatus::Failed
                    || $locked->attempt_count >= (int) config('starlink_intake.activation_workflow.recovery.automatic_retry_limit', 3)) {
                    return false;
                }
                $locked->status = ActivationDeliveryStatus::Pending;
                $locked->save();

                return true;
            }, 3);
            if (! $claimed) {
                return new ActivationRecoveryResult('state_conflict', $jobId);
            }
            $delivery->refresh();
        }
        $before = $delivery->attempt_count;
        $this->dispatch->retryDestination($delivery->job, $destination);
        $delivery->refresh();
        $changed = $delivery->attempt_count > $before;
        if ($changed) {
            $this->audit->success('starlink-intake', 'intake.activation.failed_delivery_retried', null, [
                'activation_job_id' => $jobId, 'destination' => $destination,
                'status' => $delivery->status->value, 'attempt_count' => $delivery->attempt_count,
            ]);
        } elseif ($delivery->attempt_count >= (int) config('starlink_intake.activation_workflow.recovery.automatic_retry_limit', 3)) {
            $job = $delivery->job()->with('submission')->first();
            $this->audit->error('starlink-intake', 'intake.activation.recovery_retry_exhausted', $actor, [
                'activation_job_id' => $jobId, 'destination' => $destination, 'attempt_count' => $delivery->attempt_count,
            ]);
            if ($job?->submission !== null) {
                $this->alerts->notify(ActivationOperationalAlertType::RecoveryRetryExhausted, $job->submission, $job);
            }
        }

        return new ActivationRecoveryResult($changed ? 'retried' : 'retry_deferred_or_exhausted', $jobId, $changed, $changed);
    }

    public function recoverStaleSending(int $deliveryId, bool $completion = false, bool $dryRun = false): ActivationRecoveryResult
    {
        if (! $this->gate->enabled() && ! $dryRun) {
            return new ActivationRecoveryResult('disabled');
        }
        $model = $completion ? IntakeActivationCompletionDelivery::class : IntakeActivationDelivery::class;
        $timeout = (int) config('starlink_intake.activation_workflow.recovery.'.($completion ? 'completion_sending_timeout_minutes' : 'delivery_sending_timeout_minutes'), 15);
        if ($dryRun) {
            $eligible = $model::whereKey($deliveryId)->where('status', ActivationDeliveryStatus::Sending->value)
                ->where('last_attempt_at', '<=', now()->subMinutes($timeout))->exists();

            return new ActivationRecoveryResult($eligible ? 'would_mark_uncertain' : 'not_eligible');
        }

        $delivery = DB::transaction(function () use ($model, $deliveryId, $timeout) {
            $locked = $model::query()->lockForUpdate()->find($deliveryId);
            if ($locked === null || $locked->status !== ActivationDeliveryStatus::Sending
                || $locked->last_attempt_at === null || $locked->last_attempt_at->gt(now()->subMinutes($timeout))) {
                return null;
            }
            $locked->forceFill(['status' => ActivationDeliveryStatus::Uncertain, 'error_code' => 'stale_sending_lease'])->save();
            $this->audit->error('starlink-intake', 'intake.activation.stale_sending_marked_uncertain', null, [
                'delivery_kind' => $model === IntakeActivationDelivery::class ? 'dispatch' : 'completion',
                'delivery_id' => $locked->id,
                'activation_job_id' => $locked->activation_job_id,
            ]);

            return $locked;
        }, 3);
        if ($delivery === null) {
            return new ActivationRecoveryResult('not_eligible');
        }
        $job = $delivery->job()->with('submission')->first();
        if ($job?->submission !== null) {
            $this->alerts->notify(ActivationOperationalAlertType::TelegramUncertain, $job->submission, $job);
        }

        return new ActivationRecoveryResult('marked_uncertain', $delivery->activation_job_id, true);
    }

    public function retryCompletion(int $deliveryId, bool $dryRun = false, ?User $actor = null): ActivationRecoveryResult
    {
        if (! $this->gate->enabled() && ! $dryRun) {
            return new ActivationRecoveryResult('disabled');
        }
        $delivery = IntakeActivationCompletionDelivery::query()->find($deliveryId);
        if ($delivery === null || ! in_array($delivery->status, [ActivationDeliveryStatus::Failed, ActivationDeliveryStatus::Pending], true)) {
            return new ActivationRecoveryResult('not_eligible');
        }
        if ($actor !== null && $delivery->status !== ActivationDeliveryStatus::Failed) {
            return new ActivationRecoveryResult('state_conflict', $delivery->activation_job_id);
        }
        if ($dryRun) {
            return new ActivationRecoveryResult('would_retry_completion', $delivery->activation_job_id);
        }
        if ($actor !== null) {
            $prepared = DB::transaction(function () use ($actor, $delivery): bool {
                $this->authorizeManualLocked($actor, $delivery->activation_job_id);
                $locked = IntakeActivationCompletionDelivery::query()->lockForUpdate()->find($delivery->id);
                if ($locked === null || $locked->status !== ActivationDeliveryStatus::Failed
                    || $locked->attempt_count >= (int) config('starlink_intake.activation_workflow.recovery.automatic_retry_limit', 3)) {
                    return false;
                }
                $locked->status = ActivationDeliveryStatus::Pending;
                $locked->save();

                return true;
            }, 3);
            if (! $prepared) {
                return new ActivationRecoveryResult('state_conflict', $delivery->activation_job_id);
            }
            $delivery->refresh();
            $attempted = $this->completion->retryPrepared($delivery);
        } else {
            $attempted = $delivery->status === ActivationDeliveryStatus::Pending
                ? $this->completion->retryPrepared($delivery)
                : $this->completion->retryFailed($delivery);
        }

        return new ActivationRecoveryResult($attempted ? 'retried' : 'retry_deferred_or_exhausted', $delivery->activation_job_id, $attempted, $attempted);
    }

    public function recoverExpiredPrompt(int $promptId, bool $dryRun = false, ?User $actor = null): ActivationRecoveryResult
    {
        if (! $this->gate->enabled() && ! $dryRun) {
            return new ActivationRecoveryResult('disabled');
        }
        if ($dryRun) {
            $eligible = IntakeActivationFailurePrompt::whereKey($promptId)->where('active_slot', 1)
                ->where('expires_at', '<=', now())->exists();

            return new ActivationRecoveryResult($eligible ? 'would_expire' : 'not_eligible');
        }

        return DB::transaction(function () use ($promptId, $actor): ActivationRecoveryResult {
            $this->authorizeManualLocked($actor, null);
            $prompt = IntakeActivationFailurePrompt::query()->lockForUpdate()->find($promptId);
            if ($prompt === null || $prompt->active_slot !== 1 || $prompt->expires_at->isFuture()) {
                return new ActivationRecoveryResult('not_eligible');
            }
            $job = IntakeActivationJob::query()->lockForUpdate()->find($prompt->activation_job_id);
            $prompt->status = FailurePromptStatus::Abandoned;
            $prompt->save();
            if ($job !== null && $job->status === ActivationStatus::AwaitingFailureReason) {
                $job->status = ActivationStatus::Pending;
                $job->save();
            }
            if ($job !== null && $job->status->isActive()) {
                IntakeActivationAction::where('activation_job_id', $job->id)
                    ->whereNull('consumed_at')->where('expires_at', '>', now())
                    ->update(['claimed_by_user_id' => null, 'claimed_at' => null, 'invalidated_at' => null, 'updated_at' => now()]);
            }
            $this->audit->success('starlink-intake', 'intake.activation.expired_prompt_recovered', null, [
                'activation_job_id' => $job?->id, 'failure_prompt_id' => $prompt->id,
            ]);

            return new ActivationRecoveryResult('prompt_abandoned', $job?->id, true);
        }, 3);
    }

    /** @return array<string,int> */
    public function recover(string $type, int $limit, ?int $jobId = null, bool $dryRun = false): array
    {
        $summary = ['examined' => 0, 'changed' => 0, 'external_attempted' => 0];
        if (! $this->gate->enabled() && ! $dryRun) {
            return $summary + ['disabled' => 1];
        }
        $types = $type === 'all' ? ['waiting-for-account', 'failed-dispatch', 'stale-sending', 'failed-completion', 'expired-prompts', 'operator-notices'] : [$type];
        foreach ($types as $recoveryType) {
            $results = $this->recoverType($recoveryType, $limit, $jobId, $dryRun);
            foreach ($results as $result) {
                $summary['examined']++;
                $summary['changed'] += $result->changed ? 1 : 0;
                $summary['external_attempted'] += $result->externalAttempted ? 1 : 0;
            }
        }

        return $summary;
    }

    private function authorizeManualLocked(?User $actor, ?int $jobId): void
    {
        if ($actor === null) {
            return;
        }
        $canonical = User::query()->lockForUpdate()->find($actor->id);
        if ($canonical === null || ! $this->permissions->hasExplicitPermission($canonical, PlatformPermissionService::ACTIVATIONS_RECOVER)) {
            throw new \InvalidArgumentException('permission_denied');
        }
    }

    public function auditManualDenial(User $actor, ?int $jobId): void
    {
        $this->audit->denied('starlink-intake', 'intake.activation.manual_recovery_denied', User::query()->find($actor->id), [
            'activation_job_id' => $jobId,
        ]);
    }

    /** @return list<ActivationRecoveryResult> */
    private function recoverType(string $type, int $limit, ?int $jobId, bool $dryRun): array
    {
        try {
            return match ($type) {
                'waiting-for-account' => IntakeActivationJob::where('status', ActivationStatus::WaitingForAccount->value)
                    ->when($jobId, fn ($q) => $q->whereKey($jobId))->orderBy('id')->limit($limit)->pluck('id')
                    ->map(fn (int $id) => $this->recoverWaiting($id, $dryRun))->all(),
                'failed-dispatch' => IntakeActivationDelivery::whereIn('status', [ActivationDeliveryStatus::Failed->value, ActivationDeliveryStatus::Pending->value])
                    ->when($jobId, fn ($q) => $q->where('activation_job_id', $jobId))->orderBy('id')->limit($limit)->get()
                    ->map(fn ($d) => $this->retryDispatch($d->activation_job_id, $d->destination, $dryRun))->all(),
                'stale-sending' => IntakeActivationDelivery::where('status', ActivationDeliveryStatus::Sending->value)
                    ->when($jobId, fn ($q) => $q->where('activation_job_id', $jobId))->orderBy('id')->limit($limit)->pluck('id')
                    ->map(fn (int $id) => $this->recoverStaleSending($id, false, $dryRun))->all(),
                'failed-completion' => IntakeActivationCompletionDelivery::whereIn('status', [ActivationDeliveryStatus::Failed->value, ActivationDeliveryStatus::Pending->value, ActivationDeliveryStatus::Sending->value])
                    ->when($jobId, fn ($q) => $q->where('activation_job_id', $jobId))->orderBy('id')->limit($limit)->get()
                    ->map(function (IntakeActivationCompletionDelivery $delivery) use ($dryRun): ActivationRecoveryResult {
                        if ($delivery->status === ActivationDeliveryStatus::Sending) {
                            return $this->recoverStaleSending($delivery->id, true, $dryRun);
                        }
                        if ($dryRun) {
                            return new ActivationRecoveryResult('would_retry_completion', $delivery->activation_job_id);
                        }
                        $result = $this->retryCompletion($delivery->id);
                        $attempted = $result->externalAttempted;
                        if ($attempted) {
                            $this->audit->success('starlink-intake', 'intake.activation.completion_delivery_retried', null, [
                                'activation_job_id' => $delivery->activation_job_id, 'event' => $delivery->event,
                            ]);
                        }

                        return new ActivationRecoveryResult($attempted ? 'retried' : 'not_eligible', $delivery->activation_job_id, $attempted, $attempted);
                    })->all(),
                /*
                 * The «الايميل مستخدم» notices once owed to Operators
                 * (`ActivationOperatorNoticeService`). New Activation is not
                 * Operator work (2026-10-17), so nothing is sent: a pending or
                 * failed row left from before is retired, and a `sending`
                 * lease times out as uncertain. The service re-checks under
                 * the row lock — this only picks candidates.
                 */
                'operator-notices' => IntakeActivationOperatorNotice::query()
                    ->where(function ($q): void {
                        $q->whereIn('status', [ActivationDeliveryStatus::Pending->value, ActivationDeliveryStatus::Sending->value])
                            ->orWhere(fn ($failed) => $failed->where('status', ActivationDeliveryStatus::Failed->value)
                                ->where('attempt_count', '<', (int) config('starlink_intake.activation_workflow.recovery.automatic_retry_limit', 3)));
                    })
                    ->when($jobId, fn ($q) => $q->where('activation_job_id', $jobId))->orderBy('id')->limit($limit)->pluck('id')
                    ->map(fn (int $id) => $this->operatorNotices->retire($id, $dryRun))->all(),
                'expired-prompts' => IntakeActivationFailurePrompt::where('active_slot', 1)->where('expires_at', '<=', now())
                    ->when($jobId, fn ($q) => $q->where('activation_job_id', $jobId))->orderBy('id')->limit($limit)->pluck('id')
                    ->map(fn (int $id) => $this->recoverExpiredPrompt($id, $dryRun))->all(),
                default => [],
            };
        } catch (Throwable $e) {
            throw $e;
        }
    }
}
