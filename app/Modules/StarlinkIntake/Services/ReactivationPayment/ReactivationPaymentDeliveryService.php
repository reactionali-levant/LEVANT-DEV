<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\ReactivationPayment;

use App\Modules\StarlinkIntake\Enums\ActivationDeliveryStatus as Status;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Models\ReactivationPaymentFollowUp as FollowUp;
use App\Modules\StarlinkIntake\Models\ReactivationPaymentFollowUpDelivery as Delivery;
use App\Modules\StarlinkIntake\Services\ActivationDestinationValidator;
use App\Modules\StarlinkIntake\Services\ActivationSettingsService;
use App\Modules\StarlinkIntake\Services\IntakeAuthorizationService;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeTelegramClient;
use App\Modules\StarlinkIntake\Services\Telegram\TelegramSendResult;
use App\Platform\Audit\AuditLogger;
use Illuminate\Support\Facades\DB;
use LogicException;
use Throwable;

/**
 * The Telegram messages a reactivation payment follow-up owes, as durable
 * rows: the supplier's card, and once the supplier has paid, the owning
 * Operator's notice.
 *
 * The conventions every owed message here keeps (the supplier handoff's, the
 * conversion cards'): planned inside the transaction that makes it owed, so
 * the obligation and the follow-up commit together; sent after commit, never
 * inside a transaction; retried by `intake:reactivation-payments-recover`
 * within the bounded limit and backoff; `uncertain` — Telegram may have shown
 * it — never re-sent. A failed send is a delivery state and nothing else: it
 * never creates, repeats or undoes a follow-up.
 *
 * ## Lock order
 *
 * The follow-up row, then a delivery row — the order the supplier's
 * completion takes — so a completion and a retry of the same card cannot
 * deadlock. The follow-up is locked because sending the card rewrites its
 * token hash, and a card is owed only while the follow-up is open.
 *
 * ## The supplier's card carries no hierarchy
 *
 * The supplier is an external party (`ReactivationPaymentCopy`).
 */
final readonly class ReactivationPaymentDeliveryService
{
    public function __construct(
        private ReactivationPaymentCopy $copy,
        private ActivationSettingsService $settings,
        private ActivationDestinationValidator $destinations,
        private IntakeAuthorizationService $authorization,
        private IntakeTelegramClient $telegram,
        private AuditLogger $audit,
    ) {}

    /** The supplier's card is owed — inside the creation transaction. */
    public function planSupplierLocked(FollowUp $followUp): void
    {
        $this->plan($followUp, Delivery::TO_SUPPLIER, null);
    }

    /** The owning Operator's notice is owed — inside the completion transaction. */
    public function planOperatorLocked(FollowUp $followUp, int $operatorId): void
    {
        $this->plan($followUp, Delivery::TO_OPERATOR, $operatorId);
    }

    /** After commit: send what this follow-up owes now. Failures stay retryable. */
    public function deliverFor(int $followUpId): void
    {
        try {
            $ids = Delivery::query()
                ->where('followup_id', $followUpId)
                ->where('status', Status::Pending->value)
                ->orderBy('id')->pluck('id');
            foreach ($ids as $id) {
                $this->deliver((int) $id, retry: false);
            }
        } catch (Throwable $e) {
            // The follow-up committed; the recovery sends what is still owed.
            report($e);
        }
    }

    /**
     * The paid card, edited in place: the button goes and the outcome is
     * written under it. Presentation only — the follow-up is already
     * completed, and a button that survives an edit failure is refused anyway.
     */
    public function retireSupplierCard(int $followUpId): void
    {
        try {
            $followUp = FollowUp::query()->find($followUpId);
            $card = Delivery::query()->where('followup_id', $followUpId)
                ->where('recipient', Delivery::TO_SUPPLIER)
                ->where('status', Status::Sent->value)
                ->first();
            if ($followUp === null || $card === null || $card->telegram_message_id === null || $card->telegram_chat_id === null) {
                return;
            }
            $this->telegram->editMessageText(
                $card->telegram_chat_id,
                (int) $card->telegram_message_id,
                $this->copy->supplierCardCompleted($followUp),
            );
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * The recovery's pass: pending rows nobody sent, failed ones within their
     * limits, and `sending` leases past their timeout (→ uncertain).
     *
     * @return array{examined:int,changed:int,external_attempted:int}
     */
    public function recover(int $limit, bool $dryRun = false): array
    {
        $summary = ['examined' => 0, 'changed' => 0, 'external_attempted' => 0];
        $ids = Delivery::query()
            ->where(function ($q): void {
                $q->whereIn('status', [Status::Pending->value, Status::Sending->value])
                    ->orWhere(fn ($failed) => $failed->where('status', Status::Failed->value)
                        ->where('attempt_count', '<', $this->retryLimit()));
            })
            ->orderBy('id')->limit($limit)->pluck('id');

        foreach ($ids as $id) {
            $summary['examined']++;
            $outcome = $this->retry((int) $id, $dryRun);
            if (in_array($outcome, ['sent', 'failed', 'uncertain', 'superseded', 'marked_uncertain'], true)) {
                $summary['changed']++;
            }
            if (in_array($outcome, ['sent', 'failed', 'uncertain'], true)) {
                $summary['external_attempted']++;
            }
        }

        return $summary;
    }

    /** One row's retry. The answer says what happened, for the summary and the tests. */
    public function retry(int $deliveryId, bool $dryRun = false): string
    {
        $delivery = Delivery::query()->find($deliveryId);
        if ($delivery === null) {
            return 'not_eligible';
        }
        if ($delivery->status === Status::Sending->value) {
            if ($dryRun) {
                return $this->leaseExpired($delivery) ? 'would_mark_uncertain' : 'not_eligible';
            }

            return $this->markStaleUncertain($deliveryId);
        }
        if ($dryRun) {
            return $this->retryable($delivery) ? 'would_retry' : 'not_eligible';
        }

        return $this->deliver($deliveryId, retry: true);
    }

    private function plan(FollowUp $followUp, string $recipient, ?int $operatorId): void
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Reactivation payment deliveries are planned inside the transaction that owes them.');
        }
        Delivery::query()->insertOrIgnore([[
            'followup_id' => $followUp->id,
            'recipient' => $recipient,
            'operator_id' => $operatorId,
            'status' => Status::Pending->value,
            'attempt_count' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]]);
    }

    private function deliver(int $deliveryId, bool $retry): string
    {
        $claimed = $this->claim($deliveryId, $retry);
        if (is_string($claimed)) {
            return $claimed;
        }
        [$delivery, $send] = $claimed;

        try {
            $result = $send();
        } catch (Throwable $e) {
            report($e);
            $result = TelegramSendResult::failure('application_exception');
        }

        return $this->finish($delivery, $result);
    }

    /** @return array{0:Delivery,1:callable():TelegramSendResult}|string */
    private function claim(int $deliveryId, bool $retry): array|string
    {
        // Which follow-up, read before any lock: a delivery's `followup_id`
        // never changes after it is inserted.
        $followUpId = Delivery::query()->whereKey($deliveryId)->value('followup_id');
        if ($followUpId === null) {
            return 'not_eligible';
        }

        return DB::transaction(function () use ($deliveryId, $followUpId, $retry): array|string {
            // The follow-up first, then this delivery row: the completion's order.
            $followUp = FollowUp::query()->lockForUpdate()->find($followUpId);
            $delivery = Delivery::query()->lockForUpdate()->find($deliveryId);
            if ($delivery === null) {
                return 'not_eligible';
            }
            $claimable = $delivery->status === Status::Pending->value || ($retry && $this->retryable($delivery));
            if (! $claimable) {
                return 'not_eligible';
            }
            if ($followUp === null) {
                return $this->supersede($delivery, 'followup_missing');
            }

            $plan = match ($delivery->recipient) {
                Delivery::TO_SUPPLIER => $this->supplierSend($followUp),
                Delivery::TO_OPERATOR => $this->operatorSend($delivery, $followUp),
                default => 'unknown_recipient',
            };
            if ($plan === 'supplier_destination_missing') {
                // Configuration, not staleness: the card is still owed, so this
                // is a failed attempt the recovery retries once it is fixed.
                $delivery->forceFill([
                    'status' => Status::Failed->value,
                    'attempt_count' => $delivery->attempt_count + 1,
                    'last_attempt_at' => now(),
                    'error_code' => $plan,
                ])->save();
                $this->audit->error('starlink-intake', 'intake.reactivation_payment.delivery_failed', null, $this->facts($delivery) + [
                    'status' => Status::Failed->value,
                    'error_code' => $plan,
                ]);

                return Status::Failed->value;
            }
            if (is_string($plan)) {
                return $this->supersede($delivery, $plan);
            }
            [$chatId, $topicId, $send] = $plan;

            $delivery->forceFill([
                'status' => Status::Sending->value,
                'attempt_count' => $delivery->attempt_count + 1,
                'last_attempt_at' => now(),
                'telegram_chat_id' => $chatId,
                'telegram_topic_id' => $topicId,
                'error_code' => null,
            ])->save();

            return [$delivery, $send];
        }, 3);
    }

    /** @return array{0:string,1:?int,2:callable():TelegramSendResult}|string */
    private function supplierSend(FollowUp $followUp): array|string
    {
        if (! $followUp->isOpen()) {
            return 'already_completed';
        }
        $settings = $this->settings->get();
        $chatId = trim((string) $settings->activation_group_chat_id);
        $topicId = $settings->activation_group_topic_id;
        if (! $this->destinations->validChat($chatId) || ! $this->destinations->validTopic($topicId)) {
            return 'supplier_destination_missing';
        }

        // A fresh token per card: whatever was drawn before acts on nothing.
        $token = rtrim(strtr(base64_encode(random_bytes(18)), '+/', '-_'), '=');
        $followUp->forceFill(['action_token_hash' => hash('sha256', $token)])->save();
        $text = $this->copy->supplierCard($followUp);
        $keyboard = $this->copy->supplierKeyboard($token);

        return [$chatId, $topicId, fn (): TelegramSendResult => $this->telegram->sendMessageDetailed($chatId, $text, $topicId, $keyboard)];
    }

    /** @return array{0:string,1:null,2:callable():TelegramSendResult}|string */
    private function operatorSend(Delivery $delivery, FollowUp $followUp): array|string
    {
        if ($followUp->status !== FollowUp::STATUS_COMPLETED) {
            return 'not_completed';
        }
        $operator = $delivery->operator_id === null ? null : IntakeOperator::query()->with('user')->find($delivery->operator_id);
        if ($operator === null || ! $operator->is_active || $operator->user === null || $operator->user->isDisabled()
            || preg_match('/^\d{1,32}$/', (string) $operator->telegram_id) !== 1) {
            return 'operator_unreachable';
        }
        $submission = $followUp->submission_id === null ? null : IntakeSubmission::query()->find($followUp->submission_id);
        if ($submission === null) {
            return 'request_missing';
        }
        // Still theirs to hear about: an Operator removed from the
        // Classification since is not told about its accounts.
        if ((int) $submission->owner_operator_id !== (int) $operator->id
            || ! $this->authorization->operatorCanManage($operator, $submission)) {
            return 'operator_out_of_scope';
        }

        $chatId = (string) $operator->telegram_id;
        $text = $this->copy->operatorNotice($followUp, $submission);

        return [$chatId, null, fn (): TelegramSendResult => $this->telegram->sendMessageDetailed($chatId, $text)];
    }

    private function supersede(Delivery $delivery, string $reason): string
    {
        $delivery->forceFill(['status' => Delivery::STATUS_SUPERSEDED, 'error_code' => $reason])->save();
        $this->audit->success('starlink-intake', 'intake.reactivation_payment.delivery_superseded', null, $this->facts($delivery) + [
            'reason' => $reason,
        ]);

        return 'superseded';
    }

    private function finish(Delivery $delivery, TelegramSendResult $result): string
    {
        $confirmed = $result->ok && $result->messageId !== null;
        $status = $confirmed ? Status::Sent
            : (($result->uncertain || $result->ok) ? Status::Uncertain : Status::Failed);
        $delivery->forceFill([
            'status' => $status->value,
            'telegram_message_id' => $result->messageId,
            'error_code' => $confirmed ? null : mb_substr((string) ($result->errorCode ?? 'missing_message_id'), 0, 64),
        ])->save();

        $metadata = $this->facts($delivery) + [
            'status' => $status->value,
            'error_code' => $confirmed ? null : ($result->errorCode ?? 'missing_message_id'),
        ];
        $confirmed
            ? $this->audit->success('starlink-intake', 'intake.reactivation_payment.delivery_sent', null, $metadata)
            : $this->audit->error('starlink-intake', 'intake.reactivation_payment.delivery_failed', null, $metadata);

        return $status->value;
    }

    /** @return array<string,mixed> */
    private function facts(Delivery $delivery): array
    {
        return [
            'delivery_id' => $delivery->id,
            'followup_id' => $delivery->followup_id,
            'recipient' => $delivery->recipient,
            'operator_id' => $delivery->operator_id,
            'attempt_count' => $delivery->attempt_count,
        ];
    }

    private function retryable(Delivery $delivery): bool
    {
        if ($delivery->status === Status::Pending->value) {
            return true;
        }
        if ($delivery->status !== Status::Failed->value) {
            return false;
        }
        $backoff = (int) config('starlink_intake.activation_workflow.recovery.retry_backoff_minutes', 5);

        return $delivery->attempt_count < $this->retryLimit()
            && ($delivery->last_attempt_at === null || $delivery->last_attempt_at->lte(now()->subMinutes($backoff)));
    }

    private function retryLimit(): int
    {
        return (int) config('starlink_intake.activation_workflow.recovery.automatic_retry_limit', 3);
    }

    private function leaseExpired(Delivery $delivery): bool
    {
        $timeout = (int) config('starlink_intake.activation_workflow.recovery.delivery_sending_timeout_minutes', 15);

        return $delivery->last_attempt_at === null || $delivery->last_attempt_at->lte(now()->subMinutes($timeout));
    }

    private function markStaleUncertain(int $deliveryId): string
    {
        return DB::transaction(function () use ($deliveryId): string {
            $delivery = Delivery::query()->lockForUpdate()->find($deliveryId);
            if ($delivery === null || $delivery->status !== Status::Sending->value || ! $this->leaseExpired($delivery)) {
                return 'not_eligible';
            }
            $delivery->forceFill(['status' => Status::Uncertain->value, 'error_code' => 'stale_sending_lease'])->save();
            $this->audit->error('starlink-intake', 'intake.reactivation_payment.delivery_uncertain', null, $this->facts($delivery) + [
                'reason' => 'stale_sending_lease',
            ]);

            return 'marked_uncertain';
        }, 3);
    }
}
