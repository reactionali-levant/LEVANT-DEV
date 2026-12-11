<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services;

use App\Modules\StarlinkIntake\Enums\ActivationOperationalAlertType;
use App\Modules\StarlinkIntake\Models\IntakeActivationJob;
use App\Modules\StarlinkIntake\Models\IntakeBotAdmin;
use App\Modules\StarlinkIntake\Models\IntakeOperationalAlertDelivery;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeTelegramClient;
use App\Platform\Audit\AuditLogger;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Log;
use Throwable;

final readonly class ActivationOperationalNotifier
{
    public function __construct(
        private IntakeTelegramClient $telegram,
        private AuditLogger $audit,
    ) {}

    public function notify(
        ActivationOperationalAlertType $type,
        IntakeSubmission $submission,
        ?IntakeActivationJob $job = null,
    ): void {
        try {
            $this->deliver($type, $submission, $job);
        } catch (Throwable $e) {
            report($e);
            Log::error('intake.activation.operational_alert.failed', [
                'alert_type' => $type->value,
                'submission_id' => $submission->id,
            ]);
        }
    }

    /**
     * A condition that is nobody's individual request, told to the administrators.
     *
     * Returns whether an administrator has actually been reached about this
     * exact condition — now, or on an earlier delivery of the same event.
     *
     * It used to return void, and a caller could not tell the difference
     * between "sent to three admins" and "there are no admins configured, so
     * this went nowhere". That difference matters as soon as anything tells a
     * user their administrator was informed: `can_receive_operational_alerts`
     * defaults to **false**, so an estate that never set it silently has no
     * recipients at all, and a message claiming otherwise is simply false.
     *
     * The past-tense answer is deliberate. `firstOrCreate` on the event key
     * means a standing condition alerts once rather than on every refusal, and
     * a caller asking after the second refusal still wants "yes, they know" —
     * so an existing delivery already marked `sent` counts.
     */
    public function notifySystem(ActivationOperationalAlertType $type, string $conditionKey, string $message): bool
    {
        if (! in_array($type, [
            ActivationOperationalAlertType::ImportConflictThreshold,
            ActivationOperationalAlertType::IntegrityCheckBlocker,
            ActivationOperationalAlertType::RolloutReadinessBlocker,
        ], true)) {
            return false;
        }
        $eventKey = mb_substr($type->value.':'.hash('sha256', $conditionKey), 0, 96);
        $recipients = IntakeBotAdmin::query()->where('is_active', true)->where('can_receive_operational_alerts', true)->get()
            ->filter(fn (IntakeBotAdmin $admin): bool => preg_match('/^\d{1,32}$/', $admin->telegram_id) === 1);

        if ($recipients->isEmpty()) {
            // The estate has nobody to tell. Loud in the log, because the
            // condition that triggered this is now invisible to everyone.
            Log::warning('intake.operational_alert.no_recipients', [
                'alert_type' => $type->value,
                'event_key' => $eventKey,
            ]);

            return false;
        }

        $reached = false;
        foreach ($recipients as $recipient) {
            try {
                $delivery = IntakeOperationalAlertDelivery::firstOrCreate([
                    'event_key' => $eventKey, 'bot_admin_id' => $recipient->id,
                ], [
                    'alert_type' => $type->value, 'submission_id' => null, 'status' => 'pending',
                ]);
                if (! $delivery->wasRecentlyCreated) {
                    // Already raised for this condition. Whether the
                    // administrator knows is what the earlier attempt recorded.
                    $reached = $reached || $delivery->status === 'sent';

                    continue;
                }
                $ok = $this->telegram->sendMessage($recipient->telegram_id, mb_substr($message, 0, 1000));
                $delivery->forceFill([
                    'status' => $ok ? 'sent' : 'failed', 'attempted_at' => now(),
                    'sent_at' => $ok ? now() : null, 'error_code' => $ok ? null : 'telegram_send_failed',
                ])->save();
                $reached = $reached || $ok;
            } catch (Throwable $e) {
                report($e);
                Log::error('intake.operational_alert.delivery_failed', [
                    'alert_type' => $type->value,
                    'event_key' => $eventKey,
                    'exception_class' => $e::class,
                ]);
            }
        }

        return $reached;
    }

    private function deliver(
        ActivationOperationalAlertType $type,
        IntakeSubmission $submission,
        ?IntakeActivationJob $job,
    ): void {
        $recipients = IntakeBotAdmin::query()
            ->where('is_active', true)
            ->where('can_receive_operational_alerts', true)
            ->get()
            ->filter(fn (IntakeBotAdmin $admin): bool => preg_match('/^\d{1,32}$/', $admin->telegram_id) === 1);

        if ($recipients->isEmpty()) {
            Log::warning('intake.activation.operational_alert.no_recipients', [
                'alert_type' => $type->value,
                'submission_id' => $submission->id,
            ]);
            $this->audit->error('starlink-intake', 'intake.activation.operational_alert_unavailable', null, [
                'alert_type' => $type->value,
                'submission_id' => $submission->id,
            ]);

            return;
        }

        $attempted = 0;
        $sent = 0;
        foreach ($recipients as $recipient) {
            $delivery = $this->claim($type, $submission, $job, $recipient);
            if ($delivery === null) {
                continue;
            }
            $attempted++;

            try {
                $ok = $this->telegram->sendMessage($recipient->telegram_id, $this->message($type, $submission, $job));
                $delivery->forceFill([
                    'status' => $ok ? 'sent' : 'failed',
                    'attempted_at' => now(),
                    'sent_at' => $ok ? now() : null,
                    'error_code' => $ok ? null : 'telegram_send_failed',
                ])->save();
                if ($ok) {
                    $sent++;
                }
            } catch (Throwable $e) {
                report($e);
                $delivery->forceFill([
                    'status' => 'failed',
                    'attempted_at' => now(),
                    'error_code' => 'application_failure',
                ])->saveQuietly();
            }
        }

        if ($attempted > 0) {
            $this->audit->record(
                'starlink-intake',
                'intake.activation.operational_alert_sent',
                $sent === $attempted ? 'success' : 'error',
                metadata: [
                    'alert_type' => $type->value,
                    'submission_id' => $submission->id,
                    'activation_job_id' => $job?->id,
                    'recipient_count' => $attempted,
                    'sent_count' => $sent,
                ],
            );
        }
    }

    private function claim(
        ActivationOperationalAlertType $type,
        IntakeSubmission $submission,
        ?IntakeActivationJob $job,
        IntakeBotAdmin $recipient,
    ): ?IntakeOperationalAlertDelivery {
        try {
            $delivery = IntakeOperationalAlertDelivery::firstOrCreate([
                'event_key' => $this->eventKey($type, $submission, $job),
                'bot_admin_id' => $recipient->id,
            ], [
                'alert_type' => $type->value,
                'submission_id' => $submission->id,
                'status' => 'pending',
            ]);

            return $delivery->wasRecentlyCreated ? $delivery : null;
        } catch (UniqueConstraintViolationException) {
            // A concurrent replay won the unique event/recipient claim.
            return null;
        }
    }

    /**
     * One alert per condition per recipient. A request's conditions are keyed
     * by the request; a hold is keyed by the ATTEMPT, because it belongs to one
     * attempt — a second «الايميل مستخدم» on the same held attempt is the same
     * condition and alerts nobody twice, while a hold on a later attempt of
     * the same request is a new one.
     */
    private function eventKey(ActivationOperationalAlertType $type, IntakeSubmission $submission, ?IntakeActivationJob $job): string
    {
        return $type === ActivationOperationalAlertType::KnownSerialHold && $job !== null
            ? $type->value.':job:'.$job->id
            : $type->value.':submission:'.$submission->id;
    }

    private function message(
        ActivationOperationalAlertType $type,
        IntakeSubmission $submission,
        ?IntakeActivationJob $job,
    ): string {
        $header = match ($type) {
            ActivationOperationalAlertType::WaitingForAccount => 'تنبيه تشغيلي: لا يوجد حساب متاح مطابق للطلب.',
            ActivationOperationalAlertType::MissingDestinations => 'تنبيه تشغيلي: إعدادات وجهات التفعيل والفوترة غير مكتملة.',
            ActivationOperationalAlertType::IncompleteData => 'تنبيه تشغيلي: بيانات طلب تفعيل قديم غير مكتملة.',
            ActivationOperationalAlertType::ActivationDeliveryFailed => 'تنبيه تشغيلي: تعذر إرسال رسالة التفعيل.',
            ActivationOperationalAlertType::BillingDeliveryFailed => 'تنبيه تشغيلي: تعذر إرسال رسالة الفوترة.',
            ActivationOperationalAlertType::TelegramUncertain => 'تنبيه تشغيلي: نتيجة إرسال Telegram غير مؤكدة.',
            ActivationOperationalAlertType::ButtonCleanupFailed => 'تنبيه تشغيلي: تعذر إزالة أزرار معالجة التفعيل.',
            ActivationOperationalAlertType::FailureDmFailed => 'تنبيه تشغيلي: تعذر إرسال رسالة سبب عدم التفعيل الخاصة.',
            ActivationOperationalAlertType::InvalidRelationship => 'تنبيه تشغيلي: علاقة حساب التفعيل بالطلب غير صالحة.',
            ActivationOperationalAlertType::PermissionDenied => 'تنبيه تشغيلي: رُفضت محاولة معالجة تفعيل غير مخولة.',
            ActivationOperationalAlertType::RecoveryRetryExhausted => 'تنبيه تشغيلي: استنفدت محاولة التسليم الحد الآمن لإعادة المحاولة.',
            ActivationOperationalAlertType::SerialDuplicate => 'تنبيه تشغيلي: Serial Number مسجّل على أكثر من حساب — يلزم تصحيح البيانات.',
            ActivationOperationalAlertType::KnownSerialHold => "تنبيه تشغيلي — يحتاج معالجة داخلية:\n"
                ."أفاد المورد بأن البريد الإلكتروني لحساب هذا الطلب مستخدم، لكن الجهاز مسجل على هذا الحساب نفسه.\n"
                ."لذلك لا يمكن أخذ حساب آخر تلقائياً («خذ التالي» غير آمن هنا)، ولم يُنقل السيريال ولم يتغيّر الحساب.\n"
                .'الطلب ما زال مفتوحاً ولم يُبلَّغ مقدّم الطلب.',
            ActivationOperationalAlertType::ImportConflictThreshold,
            ActivationOperationalAlertType::IntegrityCheckBlocker,
            ActivationOperationalAlertType::RolloutReadinessBlocker => 'تنبيه تشغيلي عام.',
        };

        if ($type === ActivationOperationalAlertType::KnownSerialHold && $job !== null) {
            // What whoever resolves it needs, and what the Operators were
            // told before: the account and the serial. No name, no hierarchy.
            return $header
                ."\n\nرقم الحساب: ".(string) $job->account?->account_number
                ."\nالسيريال: ".$job->identifier_value
                ."\nرقم الطلب: ".($submission->reference ?: (string) $submission->id);
        }
        if ($type !== ActivationOperationalAlertType::WaitingForAccount) {
            return $header."\nرقم الطلب: ".($submission->reference ?: (string) $submission->id);
        }

        $message = $header."\nرقم الطلب: ".($submission->reference ?: (string) $submission->id);
        if ($job !== null) {
            $message .= "\nالتصنيف: {$job->classification_name_snapshot}"
                ."\nنوع الجهاز: {$job->device_type->value}";
        }

        return $message;
    }
}
