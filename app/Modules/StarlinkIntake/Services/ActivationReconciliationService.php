<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services;

use App\Models\User;
use App\Modules\StarlinkIntake\Data\ActivationRecoveryResult;
use App\Modules\StarlinkIntake\Enums\ActivationDeliveryStatus;
use App\Modules\StarlinkIntake\Enums\ActivationStatus;
use App\Modules\StarlinkIntake\Models\IntakeActivationCompletionDelivery;
use App\Modules\StarlinkIntake\Models\IntakeActivationDelivery;
use App\Modules\StarlinkIntake\Models\IntakeActivationReconciliation;
use App\Platform\Audit\AuditLogger;
use App\Platform\Auth\Services\PlatformPermissionService;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final readonly class ActivationReconciliationService
{
    public function __construct(
        private ActivationWorkflowGate $gate,
        private ActivationDispatchReadinessService $readiness,
        private PlatformPermissionService $permissions,
        private AuditLogger $audit,
    ) {}

    public function reconcile(
        User $actor,
        int $deliveryId,
        int $expectedJobId,
        string $decision,
        string $evidenceNote,
        string $expectedChatId,
        ?int $expectedTopicId,
        ?int $messageId,
    ): ActivationRecoveryResult {
        if (! $this->gate->enabled()) {
            return new ActivationRecoveryResult('disabled');
        }
        $note = trim((string) preg_replace('/\s+/u', ' ', $evidenceNote));
        if (! in_array($decision, ['confirmed_delivered', 'confirmed_not_delivered'], true)
            || $note === '' || mb_strlen($note) > 500) {
            throw new InvalidArgumentException('invalid_reconciliation');
        }

        try {
            return DB::transaction(function () use ($actor, $deliveryId, $expectedJobId, $decision, $note, $expectedChatId, $expectedTopicId, $messageId): ActivationRecoveryResult {
                $delivery = IntakeActivationDelivery::query()->lockForUpdate()->find($deliveryId);
                $job = $delivery?->job()->lockForUpdate()->first();
                $canonical = User::query()->lockForUpdate()->find($actor->id);
                if ($canonical === null || ! $this->permissions->hasExplicitPermission($canonical, PlatformPermissionService::ACTIVATIONS_RECOVER)) {
                    throw new InvalidArgumentException('permission_denied');
                }
                if ($delivery === null || $job === null) {
                    return new ActivationRecoveryResult('not_found');
                }
                if ($job->id !== $expectedJobId) {
                    return new ActivationRecoveryResult('context_conflict', $job->id);
                }
                if (! $job->status->isActive() || $delivery->status !== ActivationDeliveryStatus::Uncertain) {
                    return new ActivationRecoveryResult('state_conflict', $job->id);
                }
                if (! hash_equals($delivery->telegram_chat_id, $expectedChatId)
                    || $delivery->telegram_topic_id !== $expectedTopicId
                    || ($decision === 'confirmed_delivered' && $delivery->destination === 'activation' && ($messageId === null || $messageId < 1))) {
                    return new ActivationRecoveryResult('context_conflict', $job->id);
                }

                $previous = $delivery->status->value;
                $delivery->forceFill([
                    'status' => $decision === 'confirmed_delivered' ? ActivationDeliveryStatus::Sent : ActivationDeliveryStatus::Failed,
                    'telegram_message_id' => $decision === 'confirmed_delivered' ? ($messageId ?? $delivery->telegram_message_id) : null,
                    'error_code' => $decision === 'confirmed_delivered' ? null : 'reconciled_not_delivered',
                ])->save();
                $record = new IntakeActivationReconciliation;
                if ($decision === 'confirmed_delivered' && $job->status->value === 'dispatch_failed'
                    && $this->readiness->lockAndCheck($job)->ready) {
                    $job->status = ActivationStatus::Pending;
                    $job->save();
                }
                $record->forceFill([
                    'activation_delivery_id' => $delivery->id,
                    'completion_delivery_id' => null,
                    'actor_user_id' => $canonical->id,
                    'previous_status' => $previous,
                    'decision' => $decision,
                    'telegram_message_id' => $messageId,
                    'evidence_note' => $note,
                    'reconciled_at' => now(),
                ])->save();
                $this->audit->success('starlink-intake', 'intake.activation.delivery_reconciled', $canonical, [
                    'activation_job_id' => $job->id,
                    'delivery_id' => $delivery->id,
                    'destination' => $delivery->destination,
                    'decision' => $decision,
                    'evidence_present' => true,
                ]);

                return new ActivationRecoveryResult('reconciled', $job->id, true);
            }, 3);
        } catch (InvalidArgumentException $e) {
            if ($e->getMessage() === 'permission_denied') {
                $this->audit->denied('starlink-intake', 'intake.activation.reconciliation_denied', User::query()->find($actor->id), ['delivery_id' => $deliveryId]);
            }
            throw $e;
        }
    }

    public function reconcileCompletion(
        User $actor,
        int $deliveryId,
        int $expectedJobId,
        string $decision,
        string $evidenceNote,
        string $expectedChatId,
        ?int $expectedTopicId,
        ?int $messageId,
    ): ActivationRecoveryResult {
        if (! $this->gate->enabled()) {
            return new ActivationRecoveryResult('disabled');
        }
        $note = trim((string) preg_replace('/\s+/u', ' ', $evidenceNote));
        if (! in_array($decision, ['confirmed_delivered', 'confirmed_not_delivered'], true)
            || $note === '' || mb_strlen($note) > 500) {
            throw new InvalidArgumentException('invalid_reconciliation');
        }

        try {
            return DB::transaction(function () use ($actor, $deliveryId, $expectedJobId, $decision, $note, $expectedChatId, $expectedTopicId, $messageId): ActivationRecoveryResult {
                $delivery = IntakeActivationCompletionDelivery::query()->lockForUpdate()->find($deliveryId);
                $job = $delivery?->job()->with(['submission', 'deliveries'])->lockForUpdate()->first();
                $canonical = User::query()->lockForUpdate()->find($actor->id);
                if ($canonical === null || ! $this->permissions->hasExplicitPermission($canonical, PlatformPermissionService::ACTIVATIONS_RECOVER)) {
                    throw new InvalidArgumentException('permission_denied');
                }
                if ($delivery === null || $job === null) {
                    return new ActivationRecoveryResult('not_found');
                }
                if ($job->id !== $expectedJobId || $job->status->isActive()
                    || $delivery->status !== ActivationDeliveryStatus::Uncertain) {
                    return new ActivationRecoveryResult('state_conflict', $job->id);
                }
                $source = $job->deliveries->firstWhere('destination', 'activation');
                $chatId = $delivery->event === 'button_cleanup' ? $source?->telegram_chat_id : (string) $job->submission?->sender_telegram_id;
                $topicId = $delivery->event === 'button_cleanup' ? $source?->telegram_topic_id : null;
                if ($chatId === null || ! hash_equals($chatId, $expectedChatId) || $topicId !== $expectedTopicId
                    || ($decision === 'confirmed_delivered' && ($messageId === null || $messageId < 1))) {
                    return new ActivationRecoveryResult('context_conflict', $job->id);
                }
                $previous = $delivery->status->value;
                $delivery->forceFill([
                    'status' => $decision === 'confirmed_delivered' ? ActivationDeliveryStatus::Sent : ActivationDeliveryStatus::Failed,
                    'telegram_message_id' => $decision === 'confirmed_delivered' ? $messageId : null,
                    'error_code' => $decision === 'confirmed_delivered' ? null : 'reconciled_not_delivered',
                ])->save();
                $record = new IntakeActivationReconciliation;
                $record->forceFill([
                    'activation_delivery_id' => null, 'completion_delivery_id' => $delivery->id,
                    'actor_user_id' => $canonical->id, 'previous_status' => $previous, 'decision' => $decision,
                    'telegram_message_id' => $messageId, 'evidence_note' => $note, 'reconciled_at' => now(),
                ])->save();
                $this->audit->success('starlink-intake', 'intake.activation.completion_reconciled', $canonical, [
                    'activation_job_id' => $job->id, 'completion_delivery_id' => $delivery->id,
                    'event' => $delivery->event, 'decision' => $decision, 'evidence_present' => true,
                ]);

                return new ActivationRecoveryResult('reconciled', $job->id, true);
            }, 3);
        } catch (InvalidArgumentException $e) {
            if ($e->getMessage() === 'permission_denied') {
                $this->audit->denied('starlink-intake', 'intake.activation.reconciliation_denied', User::query()->find($actor->id), ['completion_delivery_id' => $deliveryId]);
            }
            throw $e;
        }
    }
}
