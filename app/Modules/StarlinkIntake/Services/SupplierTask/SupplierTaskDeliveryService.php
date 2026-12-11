<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\SupplierTask;

use App\Modules\StarlinkIntake\Enums\ActivationDeliveryStatus as Status;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakeSupplierTask as Task;
use App\Modules\StarlinkIntake\Models\IntakeSupplierTaskDelivery as Delivery;
use App\Modules\StarlinkIntake\Services\ActivationDestinationValidator;
use App\Modules\StarlinkIntake\Services\ActivationSettingsService;
use App\Modules\StarlinkIntake\Services\OperatorHierarchyScopeResolver;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeTelegramClient;
use App\Modules\StarlinkIntake\Services\Telegram\TelegramSendResult;
use App\Platform\Audit\AuditLogger;
use Illuminate\Support\Facades\DB;
use LogicException;
use Throwable;

/**
 * The two messages a supplier task owes, delivered durably: the supplier's
 * card when it is created, and the requesting Operator's notice once the
 * supplier answers. There is no third: a supplier task has no requester.
 *
 * The shape of `SupplierHandoffDeliveryService`: a row is OWED inside the
 * transaction that makes it owed, SENT after commit, CLAIMED under the task's
 * row lock and then its own before any send (the order every decision takes),
 * retried by `intake:supplier-tasks-recover` within the platform's bounded
 * limit and backoff. `sent` is terminal; `uncertain` — Telegram may have
 * delivered it — is never re-sent; a Telegram failure never touches the task,
 * which committed first.
 *
 * Every claim asks again whether the message is still owed: the card only
 * while the task is open, the notice only once it is answered and only to an
 * Operator who is still active, reachable and still holds the task's
 * Classification — an Operator taken off it is not told about its accounts.
 * Anything else is `superseded` and never sent.
 *
 * The card's buttons carry a token whose SHA-256 is all that is stored, so
 * each claim of the card mints a fresh one under the task's row lock; a card
 * that never arrived carried a token nobody holds.
 */
final readonly class SupplierTaskDeliveryService
{
    public function __construct(
        private SupplierTaskCopy $copy,
        private ActivationSettingsService $settings,
        private ActivationDestinationValidator $destinations,
        private OperatorHierarchyScopeResolver $scope,
        private IntakeTelegramClient $telegram,
        private AuditLogger $audit,
    ) {}

    /** The supplier's card is owed — inside the creation transaction. */
    public function planSupplierLocked(Task $task): void
    {
        $this->plan($task, Delivery::TO_SUPPLIER, null);
    }

    /** The requesting Operator's notice is owed — inside the decision transaction. */
    public function planOperatorLocked(Task $task): void
    {
        $this->plan($task, Delivery::TO_OPERATOR, $task->requested_by_operator_id);
    }

    /** After commit: send what this task owes now. Failures stay retryable. */
    public function deliverFor(Task $task): void
    {
        try {
            $ids = Delivery::query()
                ->where('task_id', $task->id)
                ->where('status', Status::Pending->value)
                ->orderBy('id')->pluck('id');
            foreach ($ids as $id) {
                $this->deliver((int) $id, retry: false);
            }
        } catch (Throwable $e) {
            // The task committed; the recovery sends what is still owed.
            report($e);
        }
    }

    /**
     * A withdrawn task owes the supplier nothing: a card not yet sent — or
     * failed and still within its retries — is superseded now, under the
     * task's lock, so no claim can send it after. A `sending` one is left to
     * its send (it may already be on the phone) and edited the moment it is
     * confirmed sent (`deliver()`); a sent one is edited by
     * `retireSupplierCard()` after commit.
     */
    public function supersedeOwedSupplierCardLocked(Task $task, string $reason): void
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('An owed supplier card is superseded inside the transaction that ends the task.');
        }
        $owed = Delivery::query()->where('task_id', $task->id)
            ->where('recipient', Delivery::TO_SUPPLIER)
            ->whereIn('status', [Status::Pending->value, Status::Failed->value])
            ->lockForUpdate()
            ->get();
        foreach ($owed as $delivery) {
            $this->supersede($delivery, $reason);
        }
    }

    /**
     * The answered card, edited in place: the buttons go and the outcome is
     * written under it. Presentation only — the task is already final, so a
     * button that survives an edit failure is refused anyway.
     */
    public function retireSupplierCard(Task $task): void
    {
        try {
            $card = Delivery::query()->where('task_id', $task->id)
                ->where('recipient', Delivery::TO_SUPPLIER)
                ->where('status', Status::Sent->value)
                ->first();
            if ($card === null || $card->telegram_message_id === null || $card->telegram_chat_id === null) {
                return;
            }
            $this->telegram->editMessageText($card->telegram_chat_id, (int) $card->telegram_message_id, $this->copy->supplierCardDecided($task));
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

    private function plan(Task $task, string $recipient, ?int $operatorId): void
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Supplier task deliveries are planned inside the transaction that owes them.');
        }
        Delivery::query()->insertOrIgnore([[
            'task_id' => $task->id,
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

        $status = $this->finish($delivery, $result);
        if ($status === Status::Sent->value && $delivery->recipient === Delivery::TO_SUPPLIER) {
            // A withdrawal that landed while this card was on its way found no
            // sent card to edit, and the supplier must not act on a live-looking
            // card: it is said decided the moment it exists.
            $task = Task::query()->find($delivery->task_id);
            if ($task !== null && ! $task->isOpen()) {
                $this->retireSupplierCard($task);
            }
        }

        return $status;
    }

    /** @return array{0:Delivery,1:callable():TelegramSendResult}|string */
    private function claim(int $deliveryId, bool $retry): array|string
    {
        // Which task, read before any lock: a delivery's task never changes.
        $taskId = Delivery::query()->whereKey($deliveryId)->value('task_id');
        if ($taskId === null) {
            return 'not_eligible';
        }

        return DB::transaction(function () use ($deliveryId, $taskId, $retry): array|string {
            // The TASK row first, then this delivery row — the order every
            // decision takes, so a claim and an answer can never deadlock.
            $task = Task::query()->lockForUpdate()->find($taskId);
            $delivery = Delivery::query()->lockForUpdate()->find($deliveryId);
            if ($delivery === null) {
                return 'not_eligible';
            }
            $claimable = $delivery->status === Status::Pending->value || ($retry && $this->retryable($delivery));
            if (! $claimable) {
                return 'not_eligible';
            }
            if ($task === null) {
                return $this->supersede($delivery, 'task_missing');
            }

            $plan = match ($delivery->recipient) {
                Delivery::TO_SUPPLIER => $this->supplierSend($task),
                Delivery::TO_OPERATOR => $this->operatorSend($delivery, $task),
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
                $this->audit->error('starlink-intake', 'intake.supplier_task.delivery_failed', null, [
                    'delivery_id' => $delivery->id,
                    'task_id' => $delivery->task_id,
                    'recipient' => $delivery->recipient,
                    'attempt_count' => $delivery->attempt_count,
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
    private function supplierSend(Task $task): array|string
    {
        if (! $task->isOpen()) {
            return 'task_decided';
        }
        $settings = $this->settings->get();
        $chatId = trim((string) $settings->activation_group_chat_id);
        $topicId = $settings->activation_group_topic_id;
        if (! $this->destinations->validChat($chatId) || ! $this->destinations->validTopic($topicId)) {
            return 'supplier_destination_missing';
        }

        $token = rtrim(strtr(base64_encode(random_bytes(18)), '+/', '-_'), '=');
        $task->forceFill(['action_token_hash' => hash('sha256', $token)])->save();
        $text = $this->copy->supplierCard($task);
        $keyboard = $this->copy->supplierKeyboard($task, $token);

        return [$chatId, $topicId, fn (): TelegramSendResult => $this->telegram->sendMessageDetailed($chatId, $text, $topicId, $keyboard)];
    }

    /** @return array{0:string,1:null,2:callable():TelegramSendResult}|string */
    private function operatorSend(Delivery $delivery, Task $task): array|string
    {
        if ($task->isOpen()) {
            return 'task_not_decided';
        }
        $operator = $delivery->operator_id === null ? null : IntakeOperator::query()->with('user')->find($delivery->operator_id);
        if ($operator === null || ! $operator->is_active || $operator->user === null || $operator->user->isDisabled()
            || preg_match('/^\d{1,32}$/', (string) $operator->telegram_id) !== 1) {
            return 'operator_unreachable';
        }
        // The answer names an account: only an Operator still on its
        // Classification is told.
        if (! $this->scope->holdsClassification($operator->user, $task->classification_id)) {
            return 'operator_out_of_scope';
        }

        $chatId = (string) $operator->telegram_id;
        $text = $this->copy->operatorNotice($task);

        return [$chatId, null, fn (): TelegramSendResult => $this->telegram->sendMessageDetailed($chatId, $text)];
    }

    private function supersede(Delivery $delivery, string $reason): string
    {
        $delivery->forceFill(['status' => Delivery::STATUS_SUPERSEDED, 'error_code' => $reason])->save();
        $this->audit->success('starlink-intake', 'intake.supplier_task.delivery_superseded', null, [
            'delivery_id' => $delivery->id,
            'task_id' => $delivery->task_id,
            'recipient' => $delivery->recipient,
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

        $metadata = [
            'delivery_id' => $delivery->id,
            'task_id' => $delivery->task_id,
            'recipient' => $delivery->recipient,
            'attempt_count' => $delivery->attempt_count,
            'status' => $status->value,
            'error_code' => $confirmed ? null : ($result->errorCode ?? 'missing_message_id'),
        ];
        $confirmed
            ? $this->audit->success('starlink-intake', 'intake.supplier_task.delivery_sent', null, $metadata)
            : $this->audit->error('starlink-intake', 'intake.supplier_task.delivery_failed', null, $metadata);

        return $status->value;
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
            $this->audit->error('starlink-intake', 'intake.supplier_task.delivery_uncertain', null, [
                'delivery_id' => $delivery->id,
                'task_id' => $delivery->task_id,
                'recipient' => $delivery->recipient,
                'reason' => 'stale_sending_lease',
            ]);

            return 'marked_uncertain';
        }, 3);
    }
}
