<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services;

use App\Modules\StarlinkIntake\Data\ActivationRecoveryResult;
use App\Modules\StarlinkIntake\Enums\ActivationDeliveryStatus;
use App\Modules\StarlinkIntake\Enums\ActivationOperationalAlertType;
use App\Modules\StarlinkIntake\Models\IntakeActivationJob;
use App\Modules\StarlinkIntake\Models\IntakeActivationOperatorNotice as Notice;
use App\Platform\Audit\AuditLogger;
use Illuminate\Support\Facades\DB;

/**
 * Retires the «الايميل مستخدم» notices once owed to a Classification's
 * Operators. Nothing here sends anything.
 *
 * The rollover and the known-serial hold used to plan one `pending` row per
 * Operator inside the business transaction and send it after commit, with the
 * activation recovery (`operator-notices`) retrying what failed. New
 * Activation is not Operator work (owner, 2026-10-17): a rollover needs
 * nobody and a hold is an operational alert now (`ActivationRolloverService`),
 * so no row is planned any more — and a row owed before the deploy must not
 * reach an Operator afterwards.
 *
 * The recovery therefore RETIRES what is still outstanding, under the row's
 * own lock, and never sends it: a `pending` row, or a `failed` one the old
 * recovery would still have retried, becomes `superseded`
 * (`not_operator_work`). A `sending` lease is left to time out as
 * `uncertain` exactly as before — Telegram may have delivered it, and calling
 * it superseded would say it was not. `sent`, `uncertain` and `superseded` are
 * terminal and untouched. The rows stay: they are the attempt's history on the
 * activation operations page.
 *
 * A retired HOLD notice was the only word anybody would have had that the
 * attempt needs a person. If the attempt is still held, retiring it raises the
 * hold's operational alert instead — the one a hold raises now — keyed by the
 * attempt, so the other Operators' rows for the same hold, a second worker or a
 * hold alerted since alert nobody twice. A rollover notice needs nobody.
 */
final readonly class ActivationOperatorNoticeService
{
    public const RETIRED = 'not_operator_work';

    public function __construct(
        private ActivationOperationalNotifier $alerts,
        private AuditLogger $audit,
    ) {}

    /** Recovery's entry: retire an outstanding notice, or time out a stale lease. */
    public function retire(int $noticeId, bool $dryRun = false): ActivationRecoveryResult
    {
        $notice = Notice::query()->find($noticeId);
        if ($notice === null) {
            return new ActivationRecoveryResult('not_eligible');
        }
        $jobId = (int) $notice->activation_job_id;

        if ($notice->isStatus(ActivationDeliveryStatus::Sending)) {
            return $dryRun
                ? new ActivationRecoveryResult($this->leaseExpired($notice) ? 'would_mark_uncertain' : 'not_eligible', $jobId)
                : $this->markStaleUncertain($noticeId);
        }
        if ($dryRun) {
            return new ActivationRecoveryResult($this->outstanding($notice) ? 'would_retire_notice' : 'not_eligible', $jobId);
        }

        $retired = DB::transaction(function () use ($noticeId): ?Notice {
            $notice = Notice::query()->lockForUpdate()->find($noticeId);
            if ($notice === null || ! $this->outstanding($notice)) {
                return null;
            }
            $notice->forceFill(['status' => Notice::STATUS_SUPERSEDED, 'error_code' => self::RETIRED])->save();
            $this->audit->success('starlink-intake', 'intake.activation.operator_notice_superseded', null, [
                'notice_id' => $notice->id,
                'activation_job_id' => $notice->activation_job_id,
                'kind' => $notice->kind,
                'reason' => self::RETIRED,
            ]);

            return $notice;
        }, 3);
        if ($retired === null) {
            return new ActivationRecoveryResult('not_eligible', $jobId);
        }

        // After commit, and only for the worker that retired it under the lock.
        $alerted = $retired->kind === Notice::KIND_KNOWN_SERIAL_HOLD && $this->alertStillHeld($jobId);

        return new ActivationRecoveryResult('notice_retired', $jobId, true, $alerted);
    }

    /**
     * Raise the hold's operational alert if the attempt is still live. A held
     * attempt stays held until it is activated or failed, and either ends it
     * (`active_slot` cleared); the hold code itself stays as history.
     */
    private function alertStillHeld(int $jobId): bool
    {
        $job = IntakeActivationJob::query()->with(['account', 'submission'])->find($jobId);
        if ($job === null || $job->active_slot !== 1 || $job->submission === null) {
            return false;
        }
        $this->alerts->notify(ActivationOperationalAlertType::KnownSerialHold, $job->submission, $job);

        return true;
    }

    /**
     * What the old recovery would still have sent: pending, or failed inside
     * the retry limit. A failed row past the limit had already been given up,
     * and stays `failed` — that is what happened to it.
     */
    private function outstanding(Notice $notice): bool
    {
        return $notice->isStatus(ActivationDeliveryStatus::Pending)
            || ($notice->isStatus(ActivationDeliveryStatus::Failed)
                && $notice->attempt_count < (int) config('starlink_intake.activation_workflow.recovery.automatic_retry_limit', 3));
    }

    private function leaseExpired(Notice $notice): bool
    {
        $timeout = (int) config('starlink_intake.activation_workflow.recovery.delivery_sending_timeout_minutes', 15);

        return $notice->last_attempt_at === null || $notice->last_attempt_at->lte(now()->subMinutes($timeout));
    }

    private function markStaleUncertain(int $noticeId): ActivationRecoveryResult
    {
        return DB::transaction(function () use ($noticeId): ActivationRecoveryResult {
            $notice = Notice::query()->lockForUpdate()->find($noticeId);
            if ($notice === null || ! $notice->isStatus(ActivationDeliveryStatus::Sending) || ! $this->leaseExpired($notice)) {
                return new ActivationRecoveryResult('not_eligible', $notice?->activation_job_id);
            }
            $notice->forceFill(['status' => ActivationDeliveryStatus::Uncertain->value, 'error_code' => 'stale_sending_lease'])->save();
            $this->audit->error('starlink-intake', 'intake.activation.stale_sending_marked_uncertain', null, [
                'delivery_kind' => 'operator_notice',
                'delivery_id' => $notice->id,
                'activation_job_id' => $notice->activation_job_id,
            ]);

            return new ActivationRecoveryResult('marked_uncertain', $notice->activation_job_id, true);
        }, 3);
    }
}
