<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\SupplierHandoff;

use App\Modules\StarlinkIntake\Enums\ActivationDeliveryStatus as Status;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Models\IntakeSupplierHandoff as Handoff;
use App\Modules\StarlinkIntake\Models\IntakeSupplierHandoffDelivery as Delivery;
use App\Modules\StarlinkIntake\Services\ActivationDestinationValidator;
use App\Modules\StarlinkIntake\Services\ActivationSettingsService;
use App\Modules\StarlinkIntake\Services\Lifecycle\CompletionCardCopy;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeMessageCatalog;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeTelegramClient;
use App\Modules\StarlinkIntake\Services\Telegram\OperatorCardKeyboard;
use App\Modules\StarlinkIntake\Services\Telegram\RequestNoticeRelay;
use App\Modules\StarlinkIntake\Services\Telegram\TelegramSendResult;
use App\Platform\Audit\AuditLogger;
use Illuminate\Support\Facades\DB;
use LogicException;
use Throwable;

/**
 * The messages a supplier handoff owes, delivered durably: the supplier's
 * card, then — by the answer — the Operator's notice or the requester's
 * ordinary completion message (`planDecisionLocked()` says which).
 *
 * The same shape as the conversion approval cards and the Operators'
 * activation notices: a row is OWED inside the transaction that makes it owed
 * (the handoff's creation for the supplier's card, the supplier's answer for
 * the notices), SENT after commit, CLAIMED under its own row lock before any
 * send so two workers never both send it, and retried by
 * `intake:supplier-handoffs-recover` within the platform's bounded limit and
 * backoff. `sent` is terminal; `uncertain` — Telegram may have delivered it —
 * is never re-sent; a Telegram failure never touches the handoff, which
 * committed first.
 *
 * ## Never a stale message
 *
 * Every claim asks again whether the message is still owed: the supplier's
 * card only while the handoff is still waiting, the notices only once it is
 * answered, the Operator's only to an Operator who can still be reached and
 * only when the request came back to them, the requester's only while their
 * request still reads as the completion the answer made. Anything else is
 * `superseded` and never sent.
 *
 * ## The card's token is minted at the claim
 *
 * The buttons carry a secret whose SHA-256 is all that is stored, so a card
 * that must be sent again cannot be rebuilt from the database. Each claim of
 * the supplier's card mints a fresh token under the handoff's row lock and
 * replaces the hash; a card that never arrived carried a token nobody holds.
 */
final readonly class SupplierHandoffDeliveryService
{
    public function __construct(
        private SupplierHandoffCopy $copy,
        private CompletionCardCopy $completionCopy,
        private ActivationSettingsService $settings,
        private ActivationDestinationValidator $destinations,
        private IntakeMessageCatalog $messages,
        private OperatorCardKeyboard $operatorKeyboard,
        private IntakeTelegramClient $telegram,
        private AuditLogger $audit,
        private RequestNoticeRelay $noticeRelay,
    ) {}

    /** The supplier's card is owed — inside the creation transaction. */
    public function planSupplierLocked(Handoff $handoff): void
    {
        $this->guardTransaction();
        Delivery::query()->insertOrIgnore([[
            'handoff_id' => $handoff->id,
            'recipient' => Delivery::TO_SUPPLIER,
            'status' => Status::Pending->value,
            'attempt_count' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]]);
    }

    /**
     * The answer's messages are owed — inside the decision transaction.
     *
     * Who is owed what is the whole of the requester-privacy rule here:
     *
     *   * a «✅» that finished the request owes the REQUESTER their request's
     *     ordinary completion message — the same words an Operator's «إنهاء»
     *     sends, derived from the request alone — and nobody else anything:
     *     the Operator has nothing left to do;
     *   * a «✅» the completion refused owes the Operator a notice saying why
     *     the request is back with them, and the requester nothing;
     *   * a «❌» owes the Operator the supplier's note, and the requester
     *     nothing;
     *   * a «✅» on a request already finished owes nobody anything.
     *
     * There is no requester message about the handoff itself, in any branch:
     * a requester never hears that a payment was due, that the supplier was
     * asked, or what the supplier answered.
     */
    public function planDecisionLocked(Handoff $handoff, IntakeSubmission $submission): void
    {
        $this->guardTransaction();
        $row = [
            'handoff_id' => $handoff->id,
            'operator_id' => null,
            'status' => Status::Pending->value,
            'attempt_count' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ];

        if ($handoff->completedRequest()) {
            if ($this->reachableRequester($submission)) {
                Delivery::query()->insertOrIgnore([['recipient' => Delivery::TO_REQUESTER] + $row]);
            }

            return;
        }
        if ($handoff->status === Handoff::STATUS_UNRESOLVED || $handoff->returnedToOperator()) {
            Delivery::query()->insertOrIgnore([[
                'recipient' => Delivery::TO_OPERATOR,
                'operator_id' => $submission->owner_operator_id ?? $handoff->requested_by_operator_id,
            ] + $row]);
        }
    }

    /**
     * A withdrawn handoff owes the supplier nothing: its card, if still unsent
     * or failed, is superseded inside the withdrawal transaction, so no retry
     * ever starts for a question nobody is asking. A `sending` lease is left
     * to settle as any other; its buttons carry a token the withdrawal just
     * replaced, so they cannot act.
     */
    public function supersedeOwedCardLocked(Handoff $handoff): int
    {
        $this->guardTransaction();

        return Delivery::query()
            ->where('handoff_id', $handoff->id)
            ->where('recipient', Delivery::TO_SUPPLIER)
            ->whereIn('status', [Status::Pending->value, Status::Failed->value])
            ->update(['status' => Delivery::STATUS_SUPERSEDED, 'error_code' => 'handoff_cancelled', 'updated_at' => now()]);
    }

    /** After commit: send what this handoff owes now. Failures stay retryable. */
    public function deliverFor(Handoff $handoff): void
    {
        try {
            $ids = Delivery::query()
                ->where('handoff_id', $handoff->id)
                ->where('status', Status::Pending->value)
                ->orderBy('id')->pluck('id');
            foreach ($ids as $id) {
                $this->deliver((int) $id, retry: false);
            }
        } catch (Throwable $e) {
            // The handoff committed; the recovery sends what is still owed.
            report($e);
        }
    }

    /**
     * The answered — or withdrawn — card, edited in place: the buttons go and
     * the outcome is written under it. Presentation only — the handoff is
     * already terminal (and a withdrawal also replaced its token), so a button
     * that survives an edit failure is refused anyway.
     */
    public function retireSupplierCard(Handoff $handoff, IntakeSubmission $submission): void
    {
        try {
            $card = Delivery::query()->where('handoff_id', $handoff->id)
                ->where('recipient', Delivery::TO_SUPPLIER)
                ->where('status', Status::Sent->value)
                ->first();
            if ($card === null || $card->telegram_message_id === null || $card->telegram_chat_id === null) {
                return;
            }
            $this->telegram->editMessageText(
                $card->telegram_chat_id,
                (int) $card->telegram_message_id,
                $this->copy->supplierCardDecided($handoff, $submission),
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
        // Which handoff, read before any lock: a delivery's `handoff_id` never
        // changes after it is inserted.
        $handoffId = Delivery::query()->whereKey($deliveryId)->value('handoff_id');
        if ($handoffId === null) {
            return 'not_eligible';
        }

        return DB::transaction(function () use ($deliveryId, $handoffId, $retry): array|string {
            /*
             * The HANDOFF row first, then this delivery row — the order the
             * withdrawal takes (request, handoff, then the card's delivery row
             * it supersedes) and every decision takes. Locked the other way
             * round, a withdrawal and a retry of the same card deadlocked.
             * The handoff is locked at all because the supplier's card
             * rewrites its token hash, and every row's staleness is decided
             * on its state.
             */
            $handoff = Handoff::query()->lockForUpdate()->find($handoffId);
            $delivery = Delivery::query()->lockForUpdate()->find($deliveryId);
            if ($delivery === null) {
                return 'not_eligible';
            }
            $claimable = $delivery->status === Status::Pending->value || ($retry && $this->retryable($delivery));
            if (! $claimable) {
                return 'not_eligible';
            }

            $submission = $handoff === null ? null : IntakeSubmission::query()->find($handoff->submission_id);
            if ($handoff === null || $submission === null) {
                return $this->supersede($delivery, 'handoff_missing');
            }

            $plan = match ($delivery->recipient) {
                Delivery::TO_SUPPLIER => $this->supplierSend($delivery, $handoff, $submission),
                Delivery::TO_OPERATOR => $this->operatorSend($delivery, $handoff, $submission),
                Delivery::TO_REQUESTER => $this->requesterSend($handoff, $submission),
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
                $this->audit->error('starlink-intake', 'intake.supplier_handoff.delivery_failed', null, [
                    'delivery_id' => $delivery->id,
                    'handoff_id' => $delivery->handoff_id,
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
    private function supplierSend(Delivery $delivery, Handoff $handoff, IntakeSubmission $submission): array|string
    {
        if (! $handoff->isActive()) {
            return 'handoff_decided';
        }
        $settings = $this->settings->get();
        $chatId = trim((string) $settings->activation_group_chat_id);
        $topicId = $settings->activation_group_topic_id;
        if (! $this->destinations->validChat($chatId) || ! $this->destinations->validTopic($topicId)) {
            return 'supplier_destination_missing';
        }

        $token = rtrim(strtr(base64_encode(random_bytes(18)), '+/', '-_'), '=');
        $handoff->forceFill(['action_token_hash' => hash('sha256', $token)])->save();
        $text = $this->copy->supplierCard($handoff, $submission);
        $keyboard = $this->copy->supplierKeyboard($handoff, $token);

        return [$chatId, $topicId, fn (): TelegramSendResult => $this->telegram->sendMessageDetailed($chatId, $text, $topicId, $keyboard)];
    }

    /** @return array{0:string,1:null,2:callable():TelegramSendResult}|string */
    private function operatorSend(Delivery $delivery, Handoff $handoff, IntakeSubmission $submission): array|string
    {
        if ($handoff->isActive()) {
            return 'handoff_not_decided';
        }
        if (! ($handoff->status === Handoff::STATUS_UNRESOLVED || $handoff->returnedToOperator())) {
            // A «✅» that finished the request leaves the Operator nothing to do.
            return 'not_returned';
        }
        $operator = $delivery->operator_id === null ? null : IntakeOperator::query()->with('user')->find($delivery->operator_id);
        if ($operator === null || ! $operator->is_active || $operator->user === null || $operator->user->isDisabled()
            || preg_match('/^\d{1,32}$/', (string) $operator->telegram_id) !== 1) {
            return 'operator_unreachable';
        }

        $chatId = (string) $operator->telegram_id;
        $text = $this->copy->operatorNotice($handoff, $submission)."\n\n".$this->messages->operatorCard($submission);
        $keyboard = $this->operatorKeyboard->for($submission, $operator);

        return [$chatId, null, fn (): TelegramSendResult => $this->telegram->sendMessageDetailed($chatId, $text, null, $keyboard)];
    }

    /**
     * The requester's ordinary completion message — nothing about the handoff.
     * Owed only for a «✅» that finished the request, and only while it still
     * reads as that completion: a request somebody has since moved off `done`
     * is not told it was done.
     *
     * @return array{0:string,1:null,2:callable():TelegramSendResult}|string
     */
    private function requesterSend(Handoff $handoff, IntakeSubmission $submission): array|string
    {
        if (! $handoff->completedRequest()) {
            return 'not_completed';
        }
        if ($submission->status !== IntakeSubmission::STATUS_DONE) {
            return 'request_changed';
        }
        if (! $this->reachableRequester($submission)) {
            return 'requester_unreachable';
        }

        $chatId = (string) $submission->sender_telegram_id;
        $text = $this->completionCopy->customerCompleted($submission, IntakeSubmission::STATUS_DONE);
        $anchor = $submission->confirmation_telegram_message_id === null ? null : (int) $submission->confirmation_telegram_message_id;

        // Threaded onto the requester's confirmation, and copied into their
        // support relay exactly as an Operator's completion is — only for a
        // request of that relay's Classification (`RequestNoticeRelay`), and
        // only once delivered. The copy never throws, so it cannot turn this
        // delivery into a failed one that the recovery would send again.
        return [$chatId, null, function () use ($chatId, $text, $anchor, $submission): TelegramSendResult {
            $result = $this->telegram->sendMessageDetailed($chatId, $text, null, null, false, $anchor);
            if ($result->ok) {
                $this->noticeRelay->mirror($submission, $text);
            }

            return $result;
        }];
    }

    private function supersede(Delivery $delivery, string $reason): string
    {
        $delivery->forceFill(['status' => Delivery::STATUS_SUPERSEDED, 'error_code' => $reason])->save();
        $this->audit->success('starlink-intake', 'intake.supplier_handoff.delivery_superseded', null, [
            'delivery_id' => $delivery->id,
            'handoff_id' => $delivery->handoff_id,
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
            'handoff_id' => $delivery->handoff_id,
            'recipient' => $delivery->recipient,
            'attempt_count' => $delivery->attempt_count,
            'status' => $status->value,
            'error_code' => $confirmed ? null : ($result->errorCode ?? 'missing_message_id'),
        ];
        $confirmed
            ? $this->audit->success('starlink-intake', 'intake.supplier_handoff.delivery_sent', null, $metadata)
            : $this->audit->error('starlink-intake', 'intake.supplier_handoff.delivery_failed', null, $metadata);

        return $status->value;
    }

    private function reachableRequester(IntakeSubmission $submission): bool
    {
        return preg_match('/^\d{1,32}$/', (string) $submission->sender_telegram_id) === 1;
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
            $this->audit->error('starlink-intake', 'intake.supplier_handoff.delivery_uncertain', null, [
                'delivery_id' => $delivery->id,
                'handoff_id' => $delivery->handoff_id,
                'recipient' => $delivery->recipient,
                'reason' => 'stale_sending_lease',
            ]);

            return 'marked_uncertain';
        }, 3);
    }

    private function guardTransaction(): void
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Supplier handoff deliveries are planned inside the transaction that owes them.');
        }
    }
}
