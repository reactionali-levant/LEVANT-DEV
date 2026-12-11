<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\Conversion;

use App\Modules\StarlinkIntake\Enums\ActivationDeliveryStatus as Status;
use App\Modules\StarlinkIntake\Models\IntakeConversionApprovalDelivery as Delivery;
use App\Modules\StarlinkIntake\Models\IntakePartySupervisor;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Models\IntakeSubmissionConversion;
use App\Modules\StarlinkIntake\Services\Approval\ApprovalCallback;
use App\Modules\StarlinkIntake\Services\Approval\ApprovalCardRecipients;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeMessageCatalog;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeTelegramClient;
use App\Modules\StarlinkIntake\Services\Telegram\TelegramSendResult;
use App\Platform\Audit\AuditLogger;
use Illuminate\Support\Facades\DB;
use LogicException;
use Throwable;

/**
 * The Classification Supervisor's card for an Operator's conversion, delivered
 * durably.
 *
 * Every conversion waits for a Supervisor, so the card is the only thing
 * standing between a pending conversion and a request nobody is looking at. It
 * used to be one `sendMessage` after commit; a failure left the request
 * pending with no record that anyone was ever asked.
 *
 * ## Planned in the conversion, sent after it, retried until it lands
 *
 * `planLocked()` runs INSIDE the conversion transaction and owes one `pending`
 * card to every Supervisor who could decide it (`ApprovalCardRecipients` —
 * the same rule as every other approval card: active, live, reachable on
 * Telegram, and not the converter). The send happens after commit
 * (`deliverFor()`, reached through `IntakeApprovalService::requestApproval`),
 * and `intake:conversion-approvals-recover` retries a failed card within the
 * platform's bounded limit and backoff. A card is CLAIMED under its own row
 * lock before any send, so two workers never both send it, and `sent` is
 * terminal; `uncertain` — Telegram may have delivered it — is never re-sent
 * automatically. A Telegram failure never touches the conversion, which
 * committed first.
 *
 * ## Never a stale card
 *
 * Every claim asks again whether the card still describes a live decision:
 * the request still waits on THIS conversion (`pendingConversion()`), at THIS
 * revision, and the Supervisor may still decide it. A conversion approved or
 * rejected before the retry, or a newer revision, makes the card
 * `superseded` — never sent. What is already on a phone is governed by the
 * revision on its buttons, checked in the approval transaction; this only
 * stops a NEW stale card from being put there.
 *
 * The web Request Center lists the pending conversion for its Supervisors
 * whatever happened to Telegram.
 */
final readonly class ConversionApprovalDeliveryService
{
    public function __construct(
        private ApprovalCardRecipients $recipients,
        private IntakeMessageCatalog $messages,
        private IntakeTelegramClient $telegram,
        private AuditLogger $audit,
    ) {}

    /** Owe the card, inside the conversion transaction. A replay inserts nothing. */
    public function planLocked(IntakeSubmission $locked, IntakeSubmissionConversion $conversion): int
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Conversion cards are planned inside the conversion transaction.');
        }

        $now = now();
        $rows = $this->recipients->eligibleFor($locked)
            ->map(fn (IntakePartySupervisor $supervisor): array => [
                'conversion_id' => $conversion->id,
                'supervisor_id' => $supervisor->id,
                'revision' => (int) $conversion->revision,
                'status' => Status::Pending->value,
                'attempt_count' => 0,
                'created_at' => $now,
                'updated_at' => $now,
            ])->values()->all();
        $planned = $rows === [] ? 0 : Delivery::query()->insertOrIgnore($rows);

        $this->audit->success('starlink-intake', 'intake.submission.conversion_cards_planned', null, [
            'submission_id' => $locked->id,
            'conversion_id' => $conversion->id,
            'revision' => (int) $conversion->revision,
            'supervisors' => count($rows),
            'planned' => $planned,
        ]);

        return $planned;
    }

    /** After commit: send what is owed for this conversion. Failures stay retryable. */
    public function deliverFor(IntakeSubmissionConversion $conversion): void
    {
        try {
            $ids = Delivery::query()
                ->where('conversion_id', $conversion->id)
                ->where('status', Status::Pending->value)
                ->orderBy('id')->pluck('id');
            foreach ($ids as $id) {
                $this->deliver((int) $id, retry: false);
            }
        } catch (Throwable $e) {
            // The conversion committed; the recovery sends what is still owed.
            report($e);
        }
    }

    /**
     * The recovery's pass: pending cards nobody sent, failed ones within their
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

    /** One card's retry. The answer says what happened, for the summary and the tests. */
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
        [$delivery, $supervisor, $submission] = $claimed;

        try {
            $result = $this->telegram->sendMessageDetailed(
                $supervisor->telegram_id,
                $this->messages->approvalRequestCard($submission),
                null,
                ApprovalCallback::keyboard($submission),
            );
        } catch (Throwable $e) {
            report($e);
            $result = TelegramSendResult::failure('application_exception');
        }

        return $this->finish($delivery, $result);
    }

    /** @return array{0:Delivery,1:IntakePartySupervisor,2:IntakeSubmission}|string */
    private function claim(int $deliveryId, bool $retry): array|string
    {
        return DB::transaction(function () use ($deliveryId, $retry): array|string {
            $delivery = Delivery::query()->lockForUpdate()->find($deliveryId);
            if ($delivery === null) {
                return 'not_eligible';
            }
            $claimable = $delivery->status === Status::Pending->value || ($retry && $this->retryable($delivery));
            if (! $claimable) {
                return 'not_eligible';
            }

            $submission = IntakeSubmission::query()
                ->whereKey(IntakeSubmissionConversion::query()->whereKey($delivery->conversion_id)->value('submission_id'))
                ->first();
            $supervisor = $submission === null ? null
                : $this->recipients->eligibleFor($submission)->firstWhere('id', $delivery->supervisor_id);
            $stale = $this->staleReason($delivery, $submission, $supervisor);
            if ($stale !== null) {
                $delivery->forceFill(['status' => Delivery::STATUS_SUPERSEDED, 'error_code' => $stale])->save();
                $this->audit->success('starlink-intake', 'intake.submission.conversion_card_superseded', null, [
                    'delivery_id' => $delivery->id,
                    'conversion_id' => $delivery->conversion_id,
                    'revision' => $delivery->revision,
                    'reason' => $stale,
                ]);

                return 'superseded';
            }
            /** @var IntakeSubmission $submission */
            /** @var IntakePartySupervisor $supervisor */
            $delivery->forceFill([
                'status' => Status::Sending->value,
                'attempt_count' => $delivery->attempt_count + 1,
                'last_attempt_at' => now(),
                'telegram_chat_id' => (string) $supervisor->telegram_id,
                'error_code' => null,
            ])->save();

            return [$delivery, $supervisor, $submission];
        }, 3);
    }

    /**
     * Why this card no longer describes a decision anybody can take, or null.
     * The order is the precision of the answer, not a priority: any one of
     * them is enough never to send.
     */
    private function staleReason(Delivery $delivery, ?IntakeSubmission $submission, ?IntakePartySupervisor $supervisor): ?string
    {
        if ($submission === null) {
            return 'submission_missing';
        }
        if ((int) $submission->command_revision !== (int) $delivery->revision) {
            return 'revision_moved';
        }
        if ($submission->pendingConversion()?->id !== $delivery->conversion_id) {
            return 'conversion_decided';
        }
        if ($supervisor === null) {
            return 'supervisor_not_eligible';
        }

        return null;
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
            'conversion_id' => $delivery->conversion_id,
            'revision' => $delivery->revision,
            'supervisor_id' => $delivery->supervisor_id,
            'attempt_count' => $delivery->attempt_count,
            'status' => $status->value,
            'error_code' => $confirmed ? null : ($result->errorCode ?? 'missing_message_id'),
        ];
        $confirmed
            ? $this->audit->success('starlink-intake', 'intake.submission.conversion_card_sent', null, $metadata)
            : $this->audit->error('starlink-intake', 'intake.submission.conversion_card_failed', null, $metadata);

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
            $this->audit->error('starlink-intake', 'intake.submission.conversion_card_uncertain', null, [
                'delivery_id' => $delivery->id,
                'conversion_id' => $delivery->conversion_id,
                'reason' => 'stale_sending_lease',
            ]);

            return 'marked_uncertain';
        }, 3);
    }
}
