<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services;

use App\Modules\StarlinkIntake\Enums\ActivationActionType;
use App\Modules\StarlinkIntake\Enums\ActivationDeliveryStatus;
use App\Modules\StarlinkIntake\Enums\ActivationOperationalAlertType;
use App\Modules\StarlinkIntake\Enums\ActivationStatus;
use App\Modules\StarlinkIntake\Models\IntakeActivationAction;
use App\Modules\StarlinkIntake\Models\IntakeActivationDelivery;
use App\Modules\StarlinkIntake\Models\IntakeActivationJob;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeTelegramClient;
use App\Modules\StarlinkIntake\Services\Telegram\TelegramSendResult;
use App\Platform\Audit\AuditLogger;
use Illuminate\Support\Facades\DB;
use Throwable;

final readonly class ActivationDispatchService
{
    private const ACTION_TTL_HOURS = 48;

    public function __construct(
        private ActivationWorkflowGate $gate,
        private ActivationMessageFactory $messages,
        private IntakeTelegramClient $telegram,
        private ActivationOperationalNotifier $alerts,
        private AuditLogger $audit,
    ) {}

    public function dispatch(IntakeActivationJob $job): void
    {
        if (! $this->gate->enabled()) {
            return;
        }

        try {
            $settings = $this->gate->assertReady();
            $job = $job->fresh(['account', 'submission']);
            if ($job === null || $job->status === ActivationStatus::WaitingForAccount) {
                return;
            }
            if (! $this->validRelationship($job)) {
                if ($job?->submission !== null) {
                    $this->alerts->notify(ActivationOperationalAlertType::InvalidRelationship, $job->submission, $job);
                }

                return;
            }

            $this->sendDestination($job, 'activation', (string) $settings->activation_group_chat_id, $settings->activation_group_topic_id);
            $this->sendDestination($job, 'billing', (string) $settings->billing_group_chat_id, $settings->billing_group_topic_id);
            $this->refreshJobDispatchStatus($job);
        } catch (Throwable $e) {
            report($e);
            $fresh = $job->fresh(['submission']);
            if ($fresh?->submission !== null) {
                $this->alerts->notify(ActivationOperationalAlertType::InvalidRelationship, $fresh->submission, $fresh);
            }
        }
    }

    public function retryDestination(IntakeActivationJob $job, string $destination): void
    {
        if (! $this->gate->enabled() || ! in_array($destination, ['activation', 'billing'], true)) {
            return;
        }
        $settings = $this->gate->assertReady();
        $job = $job->fresh(['account', 'submission']);
        if ($job === null || ! $this->validRelationship($job)) {
            return;
        }
        $chatId = $destination === 'activation' ? (string) $settings->activation_group_chat_id : (string) $settings->billing_group_chat_id;
        $topicId = $destination === 'activation' ? $settings->activation_group_topic_id : $settings->billing_group_topic_id;
        $this->sendDestination($job, $destination, $chatId, $topicId);
        $this->refreshJobDispatchStatus($job);
    }

    private function sendDestination(IntakeActivationJob $job, string $destination, string $chatId, ?int $topicId): void
    {
        if ($destination === 'activation') {
            $tokens = $this->claimActivationDelivery($job, $chatId, $topicId);
            if ($tokens === null) {
                return;
            }
            $keyboard = [[
                ['text' => '✅ تم التفعيل', 'callback_data' => 'ia:'.$tokens['activate']],
                ['text' => '❌ لم يتم التفعيل', 'callback_data' => 'ia:'.$tokens['fail']],
            ]];
            $result = $this->telegram->sendMessageDetailed($chatId, $this->messages->activation($job), $topicId, $keyboard);
            $this->finishDelivery($job, $destination, $result);

            return;
        }
        if ($this->claimDelivery($job, $destination, $chatId, $topicId)) {
            $result = $this->telegram->sendMessageDetailed($chatId, $this->messages->billing($job), $topicId);
            $this->finishDelivery($job, $destination, $result);
        }
    }

    /** @return array{activate:string,fail:string}|null */
    private function claimActivationDelivery(IntakeActivationJob $job, string $chatId, ?int $topicId): ?array
    {
        return DB::transaction(function () use ($job, $chatId, $topicId): ?array {
            if (! $this->claimDeliveryLocked($job->id, 'activation', $chatId, $topicId)) {
                return null;
            }

            return [
                'activate' => $this->rotateAction($job->id, ActivationActionType::Activate),
                'fail' => $this->rotateAction($job->id, ActivationActionType::Fail),
            ];
        }, 3);
    }

    private function claimDelivery(IntakeActivationJob $job, string $destination, string $chatId, ?int $topicId): bool
    {
        return DB::transaction(fn (): bool => $this->claimDeliveryLocked($job->id, $destination, $chatId, $topicId), 3);
    }

    private function claimDeliveryLocked(int $jobId, string $destination, string $chatId, ?int $topicId): bool
    {
        $delivery = IntakeActivationDelivery::firstOrCreate([
            'activation_job_id' => $jobId,
            'destination' => $destination,
        ], [
            'telegram_chat_id' => $chatId,
            'telegram_topic_id' => $topicId,
            'status' => ActivationDeliveryStatus::Pending,
        ]);
        $delivery = IntakeActivationDelivery::query()->lockForUpdate()->find($delivery->id);
        if ($delivery === null || in_array($delivery->status, [ActivationDeliveryStatus::Sent, ActivationDeliveryStatus::Uncertain, ActivationDeliveryStatus::Sending], true)) {
            return false;
        }
        $retryLimit = (int) config('starlink_intake.activation_workflow.recovery.automatic_retry_limit', 3);
        $backoff = (int) config('starlink_intake.activation_workflow.recovery.retry_backoff_minutes', 5);
        if ($delivery->status === ActivationDeliveryStatus::Failed
            && ($delivery->attempt_count >= $retryLimit || $delivery->last_attempt_at?->gt(now()->subMinutes($backoff)))) {
            return false;
        }

        $delivery->forceFill([
            'telegram_chat_id' => $chatId,
            'telegram_topic_id' => $topicId,
            'status' => ActivationDeliveryStatus::Sending,
            'attempt_count' => $delivery->attempt_count + 1,
            'last_attempt_at' => now(),
            'error_code' => null,
        ])->save();
        $this->audit->success('starlink-intake', 'intake.activation.delivery_claimed', null, [
            'activation_job_id' => $jobId,
            'destination' => $destination,
            'attempt_count' => $delivery->attempt_count,
        ]);

        return true;
    }

    private function rotateAction(int $jobId, ActivationActionType $type): string
    {
        $token = rtrim(strtr(base64_encode(random_bytes(18)), '+/', '-_'), '=');
        $action = IntakeActivationAction::firstOrNew([
            'activation_job_id' => $jobId,
            'action' => $type->value,
        ]);
        $action->forceFill([
            'token_hash' => hash('sha256', $token),
            'expires_at' => now()->addHours(self::ACTION_TTL_HOURS),
            'claimed_by_user_id' => null,
            'claimed_at' => null,
            'consumed_at' => null,
            'invalidated_at' => null,
        ])->save();

        return $token;
    }

    private function finishDelivery(IntakeActivationJob $job, string $destination, TelegramSendResult $result): void
    {
        $confirmed = $result->ok && $result->messageId !== null;
        $status = $confirmed
            ? ActivationDeliveryStatus::Sent
            : (($result->uncertain || $result->ok) ? ActivationDeliveryStatus::Uncertain : ActivationDeliveryStatus::Failed);
        IntakeActivationDelivery::where('activation_job_id', $job->id)->where('destination', $destination)->update([
            'status' => $status->value,
            'telegram_message_id' => $result->messageId,
            'error_code' => $confirmed ? null : mb_substr((string) ($result->errorCode ?? 'missing_message_id'), 0, 64),
            'updated_at' => now(),
        ]);

        $action = $confirmed ? 'sent' : (($result->uncertain || $result->ok) ? 'uncertain' : 'failed');
        $metadata = ['activation_job_id' => $job->id, 'error_code' => $result->errorCode ?? ($confirmed ? null : 'missing_message_id')];
        if ($confirmed) {
            $this->audit->success('starlink-intake', "intake.activation.{$destination}_message_{$action}", null, $metadata);
        } else {
            $this->audit->error('starlink-intake', "intake.activation.{$destination}_message_{$action}", null, $metadata);
        }
        if (! $confirmed && $job->submission !== null) {
            $type = ($result->uncertain || $result->ok)
                ? ActivationOperationalAlertType::TelegramUncertain
                : ($destination === 'activation' ? ActivationOperationalAlertType::ActivationDeliveryFailed : ActivationOperationalAlertType::BillingDeliveryFailed);
            $this->alerts->notify($type, $job->submission, $job);
        }
    }

    private function refreshJobDispatchStatus(IntakeActivationJob $job): void
    {
        DB::transaction(function () use ($job): void {
            $locked = IntakeActivationJob::query()->lockForUpdate()->find($job->id);
            if ($locked === null || ! in_array($locked->status, [ActivationStatus::Pending, ActivationStatus::DispatchFailed], true)) {
                return;
            }
            $deliveries = IntakeActivationDelivery::where('activation_job_id', $job->id)->get()->keyBy('destination');
            $ready = $deliveries->get('activation')?->status === ActivationDeliveryStatus::Sent
                && $deliveries->get('billing')?->status === ActivationDeliveryStatus::Sent
                && ($deliveries->get('activation')?->telegram_message_id ?? 0) > 0;
            $locked->status = $ready ? ActivationStatus::Pending : ActivationStatus::DispatchFailed;
            $locked->save();
        }, 3);
    }

    private function validRelationship(IntakeActivationJob $job): bool
    {
        /*
         * The V2 predicate, mirrored from
         * ActivationWorkflowService::processableRelationship — see the note
         * there for why the old `allocation_status = reserved` and
         * classification-equality clauses are gone. The two must agree, or a
         * job could be dispatched that the decision buttons then refuse.
         */
        return $job->account !== null
            && $job->starlink_account_id === $job->account->id
            && $job->classification_id !== null
            && $job->account->device_type === $job->device_type;
    }
}
