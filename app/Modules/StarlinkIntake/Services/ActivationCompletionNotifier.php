<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services;

use App\Modules\StarlinkIntake\Enums\ActivationDeliveryStatus;
use App\Modules\StarlinkIntake\Enums\ActivationOperationalAlertType;
use App\Modules\StarlinkIntake\Models\IntakeActivationCompletionDelivery;
use App\Modules\StarlinkIntake\Models\IntakeActivationDelivery;
use App\Modules\StarlinkIntake\Models\IntakeActivationJob;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeTelegramClient;
use App\Modules\StarlinkIntake\Services\Telegram\RequestNoticeRelay;
use App\Modules\StarlinkIntake\Services\Telegram\TelegramSendResult;
use App\Platform\Audit\AuditLogger;
use Illuminate\Support\Facades\DB;
use Throwable;

final readonly class ActivationCompletionNotifier
{
    public function __construct(
        private IntakeTelegramClient $telegram,
        private ActivationOperationalNotifier $alerts,
        private AuditLogger $audit,
        private RequestNoticeRelay $noticeRelay,
    ) {}

    public function success(IntakeActivationJob $job): void
    {
        $job->loadMissing('submission', 'account');
        if ($job->submission === null || $job->account === null) {
            return;
        }
        $this->sendSender($job, 'sender_success', $this->successText($job));
        $this->removeButtons($job);
    }

    public function failure(IntakeActivationJob $job): void
    {
        $job->loadMissing('submission');
        if ($job->submission === null || $job->failure_reason === null) {
            return;
        }
        $this->sendSender($job, 'sender_failure', $this->failureText($job));
        $this->removeButtons($job);
    }

    /**
     * An attempt replaced through «خذ التالي»: its supplier message loses its
     * buttons, and the requester hears NOTHING — their request is still
     * running, on the next attempt. The cleanup is the same claimed,
     * retryable `button_cleanup` delivery a decided attempt gets.
     */
    public function retireAttempt(IntakeActivationJob $job): void
    {
        $this->removeButtons($job);
    }

    /**
     * One builder per outcome, shared by the first send and the retry path.
     * They used to be four verbatim copies of two texts — one contract in two
     * places — and the device-first redesign is exactly the kind of change
     * that would have silently updated half of them.
     */
    private function successText(IntakeActivationJob $job): string
    {
        return "✅ تم تفعيل الجهاز {$job->account->account_number}\n\n"
            ."نوع الطلب: تفعيل جديد\n"
            ."الحالة: تم التفعيل\n"
            ."ملاحظة: سيعمل الجهاز خلال 4 ساعات\n\n"
            ."رقم الطلب: {$job->submission->reference}";
    }

    private function failureText(IntakeActivationJob $job): string
    {
        // No device in the headline: a failed activation often never bound
        // one, and a pool account it touched is not "the sender's device".
        return "⚠️ لم يتم تفعيل الجهاز\n\n"
            ."نوع الطلب: تفعيل جديد\n"
            ."الحالة: لم يتم التفعيل\n"
            ."السبب: {$job->failure_reason}\n"
            ."تم إنهاء الطلب بعد قرار قسم التفعيل.\n\n"
            ."رقم الطلب: {$job->submission->reference}";
    }

    public function retryFailed(IntakeActivationCompletionDelivery $delivery): bool
    {
        return $this->retryDelivery($delivery, ActivationDeliveryStatus::Failed, true);
    }

    public function retryPrepared(IntakeActivationCompletionDelivery $delivery): bool
    {
        return $this->retryDelivery($delivery, ActivationDeliveryStatus::Pending, false);
    }

    private function retryDelivery(IntakeActivationCompletionDelivery $delivery, ActivationDeliveryStatus $expected, bool $allowFailed): bool
    {
        if ($delivery->status !== $expected) {
            return false;
        }
        $job = $delivery->job()->with(['submission', 'account'])->first();
        if ($job === null) {
            return false;
        }
        if ($delivery->event === 'sender_success' && $job->status->value === 'activated') {
            $this->sendSender($job, 'sender_success', $this->successText($job), $allowFailed);
        } elseif ($delivery->event === 'sender_failure' && $job->status->value === 'failed' && $job->failure_reason !== null) {
            $this->sendSender($job, 'sender_failure', $this->failureText($job), $allowFailed);
        } elseif ($delivery->event === 'button_cleanup' && ! $job->status->isActive()) {
            $this->removeButtons($job, $allowFailed);
        } else {
            return false;
        }

        return $delivery->fresh()->attempt_count > $delivery->attempt_count;
    }

    private function sendSender(IntakeActivationJob $job, string $event, string $text, bool $allowFailed = false): void
    {
        if (preg_match('/^\d{1,32}$/', (string) $job->submission?->sender_telegram_id) !== 1) {
            return;
        }
        $delivery = $this->claim($job->id, $event, $allowFailed);
        if ($delivery === null) {
            return;
        }

        $anchor = $job->submission->confirmation_telegram_message_id;

        try {
            $result = $this->telegram->sendMessageDetailed(
                $job->submission->sender_telegram_id,
                $text,
                // A visual reply to the requester's own confirmation when the
                // anchor exists; null degrades to the plain send. The retry
                // path shares this method, so it inherits the behaviour.
                replyToMessageId: $anchor === null ? null : (int) $anchor,
            );
            $this->finish($delivery, $result);
            $this->auditResult('sender_notification', $job, $result);
            // After the delivery is recorded, and only once it was delivered:
            // the relay copy follows `RequestNoticeRelay` (own Classification
            // only) and never fails the requester's own message.
            if ($result->ok) {
                $this->noticeRelay->mirror($job->submission, $text);
            }
        } catch (Throwable $e) {
            report($e);
            $failure = TelegramSendResult::failure('application_exception');
            $this->finish($delivery, $failure);
            $this->auditResult('sender_notification', $job, $failure);
        }
    }

    private function removeButtons(IntakeActivationJob $job, bool $allowFailed = false): void
    {
        $source = IntakeActivationDelivery::query()
            ->where('activation_job_id', $job->id)
            ->where('destination', 'activation')
            ->where('status', ActivationDeliveryStatus::Sent->value)
            ->first();
        if ($source === null || $source->telegram_message_id === null) {
            return;
        }
        $delivery = $this->claim($job->id, 'button_cleanup', $allowFailed);
        if ($delivery === null) {
            return;
        }

        try {
            $result = $this->telegram->editMessageReplyMarkupDetailed($source->telegram_chat_id, $source->telegram_message_id);
            $this->finish($delivery, $result);
            $this->auditResult('buttons_removed', $job, $result);
            if (! $result->ok && $job->submission !== null) {
                $this->alerts->notify(ActivationOperationalAlertType::ButtonCleanupFailed, $job->submission, $job);
            }
        } catch (Throwable $e) {
            report($e);
            $this->finish($delivery, TelegramSendResult::failure('application_exception'));
            if ($job->submission !== null) {
                $this->alerts->notify(ActivationOperationalAlertType::ButtonCleanupFailed, $job->submission, $job);
            }
        }
    }

    private function claim(int $jobId, string $event, bool $allowFailed = false): ?IntakeActivationCompletionDelivery
    {
        return DB::transaction(function () use ($jobId, $event, $allowFailed): ?IntakeActivationCompletionDelivery {
            $delivery = IntakeActivationCompletionDelivery::firstOrCreate([
                'activation_job_id' => $jobId,
                'event' => $event,
            ], ['status' => ActivationDeliveryStatus::Pending]);
            $delivery = IntakeActivationCompletionDelivery::query()->lockForUpdate()->find($delivery->id);
            if ($delivery === null || (! $allowFailed && $delivery->status !== ActivationDeliveryStatus::Pending)
                || ($allowFailed && $delivery->status !== ActivationDeliveryStatus::Failed)) {
                return null;
            }
            $retryLimit = (int) config('starlink_intake.activation_workflow.recovery.automatic_retry_limit', 3);
            $backoff = (int) config('starlink_intake.activation_workflow.recovery.retry_backoff_minutes', 5);
            if ($allowFailed && ($delivery->attempt_count >= $retryLimit
                || $delivery->last_attempt_at?->gt(now()->subMinutes($backoff)))) {
                return null;
            }
            $delivery->forceFill([
                'status' => ActivationDeliveryStatus::Sending,
                'attempt_count' => $delivery->attempt_count + 1,
                'last_attempt_at' => now(),
            ])->save();

            return $delivery;
        }, 3);
    }

    private function finish(IntakeActivationCompletionDelivery $delivery, TelegramSendResult $result): void
    {
        $confirmed = $result->ok && $result->messageId !== null;
        $delivery->forceFill([
            'status' => $confirmed ? ActivationDeliveryStatus::Sent : (($result->uncertain || $result->ok) ? ActivationDeliveryStatus::Uncertain : ActivationDeliveryStatus::Failed),
            'telegram_message_id' => $result->messageId,
            'error_code' => $confirmed ? null : mb_substr((string) ($result->errorCode ?? 'missing_message_id'), 0, 64),
        ])->save();
    }

    private function auditResult(string $event, IntakeActivationJob $job, TelegramSendResult $result): void
    {
        $confirmed = $result->ok && $result->messageId !== null;
        $action = 'intake.activation.'.$event.'_'.($confirmed ? 'sent' : 'failed');
        $metadata = ['activation_job_id' => $job->id, 'error_code' => $result->errorCode ?? ($confirmed ? null : 'missing_message_id')];
        $confirmed
            ? $this->audit->success('starlink-intake', $action, null, $metadata)
            : $this->audit->error('starlink-intake', $action, null, $metadata);
    }
}
