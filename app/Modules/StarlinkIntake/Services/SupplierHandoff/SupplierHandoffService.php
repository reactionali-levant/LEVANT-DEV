<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\SupplierHandoff;

use App\Models\User;
use App\Modules\StarlinkIntake\Exceptions\SupplierHandoffRefused;
use App\Modules\StarlinkIntake\Models\IntakeCompletionDraft;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Models\IntakeSupplierHandoff as Handoff;
use App\Modules\StarlinkIntake\Services\ActivationAuthorizationService;
use App\Modules\StarlinkIntake\Services\ActivationWorkflowService;
use App\Modules\StarlinkIntake\Services\Lifecycle\RequestCompletionService;
use App\Modules\StarlinkIntake\Services\SupplierTask\PaymentCardNumberGuard;
use App\Modules\StarlinkIntake\Services\SupplierTask\SupplierTaskOperatorFlow;
use App\Modules\StarlinkIntake\Services\SupplierTask\SupplierTaskService;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeTelegramClient;
use App\Platform\Audit\AuditLogger;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * «إحالة للمورد»: an Operator hands one of their pending requests to the
 * supplier for one question, and the supplier answers it.
 *
 * ## What a handoff is not
 *
 * Not a conversion — the request's `command`, payload and revision are
 * untouched. Not an activation job — nothing is reserved, bound or dispatched.
 * Not a status — the request stays `pending` with its `approval_status` while
 * the supplier holds it. While a handoff is active the request is the
 * supplier's (`IntakeSubmission::isOperatorActionable()` is false, so no
 * Operator can stage, finish or convert it). The supplier's «✅» finishes it,
 * through the completion boundary; their «❌» returns it to the Operator.
 *
 * ## Who may do what
 *
 * Only the request's own Operator may hand it off or withdraw it — over the
 * web under fresh two-factor, from the Operator bot under the Telegram binding
 * that already authenticates every Operator action there, or through the Hermes
 * agent's bearer endpoint (`CHANNEL_AGENT`, where the controller refuses an
 * admin identity in place of a human's fresh-2FA session) — and it is
 * re-checked here under the request's row lock, whichever surface asked
 * (`SupplierHandoffEligibility`, the one rule every surface draws its buttons
 * from). The audit row names the channel. Only a platform
 * user holding `activations.process`, identified by the Telegram chat that
 * pressed the button (`ActivationAuthorizationService`, the same authority as
 * the activation card's buttons), may answer. The button's token is checked
 * against the stored hash, and a decided handoff refuses every button,
 * including a replay of its own.
 *
 * ## Lock order
 *
 * Request row, then handoff row, then a delivery row — one order for
 * creation, every decision, the withdrawal and the delivery claim (which
 * takes the handoff before its delivery row), so no two of them can
 * deadlock.
 *
 * ## Answers
 *
 * «✅»: resolved, and the request is finished `done` in the same transaction
 * (`resolve()`); the requester hears only their request's ordinary completion
 * and the Operator nothing — unless the completion refused, when the request
 * is back with them and they are told why. «❌»: the supplier must say why,
 * in a private chat; unresolved, the request is back with its Operator, who
 * alone is told. The requester never hears of a handoff, either way.
 */
final readonly class SupplierHandoffService
{
    public const REASON_TEXT_MAX = 500;

    public const NOTE_PROMPT_TTL_MINUTES = 30;

    private const CANCEL = ['/الغاء', '/إلغاء', '/cancel'];

    /** Where an Operator's handoff or withdrawal came from, for the audit row. */
    public const CHANNEL_WEB = 'web';

    public const CHANNEL_TELEGRAM = 'telegram';

    /**
     * The Hermes automated operator, via its bearer "agent" endpoint. Distinct
     * from `web` because that one means an interactive cookie session with fresh
     * 2FA, and the agent route carries neither — the channel is the only field
     * that tells an automated escalation apart from a human one in the audit log.
     */
    public const CHANNEL_AGENT = 'agent';

    public function __construct(
        private SupplierHandoffEligibility $eligibility,
        private ActivationAuthorizationService $processors,
        private ActivationWorkflowService $activation,
        private SupplierHandoffDeliveryService $deliveries,
        private RequestCompletionService $completion,
        private SupplierHandoffCopy $copy,
        private IntakeTelegramClient $telegram,
        private AuditLogger $audit,
    ) {}

    // ---- the Operator hands a request off -------------------------------------------

    /**
     * @throws SupplierHandoffRefused
     */
    public function create(User $actor, IntakeOperator $operator, int $submissionId, string $reason, ?string $text, int $expectedRevision, string $channel = self::CHANNEL_WEB): Handoff
    {
        $reasonText = $text === null ? '' : trim($text);
        if (! in_array($reason, Handoff::REASONS, true)
            || ($reason === Handoff::REASON_OTHER && ($reasonText === '' || mb_strlen($reasonText) > self::REASON_TEXT_MAX))) {
            throw $this->refuse($actor, $submissionId, 'validation_error', 'invalid_reason', $channel);
        }
        if (PaymentCardNumberGuard::contains($reasonText)) {
            // The words go to the supplier's group and the Request Center:
            // LEVANT never carries a card number, here as on a supplier task.
            throw $this->refuse($actor, $submissionId, 'validation_error', 'card_number', $channel);
        }

        try {
            $handoff = DB::transaction(function () use ($actor, $operator, $submissionId, $reason, $reasonText, $expectedRevision, $channel): Handoff {
                $locked = IntakeSubmission::query()->whereKey($submissionId)->lockForUpdate()->first();
                $refusal = $this->creationRefusal($operator, $locked, $expectedRevision, lock: true);
                if ($refusal !== null) {
                    throw new SupplierHandoffRefused($refusal[0], $refusal[1]);
                }
                /** @var IntakeSubmission $locked */
                $handoff = new Handoff;
                $handoff->forceFill([
                    'submission_id' => $locked->id,
                    'command_revision' => (int) $locked->command_revision,
                    'reason_code' => $reason,
                    'reason_text' => $reason === Handoff::REASON_OTHER ? $reasonText : null,
                    'status' => Handoff::STATUS_ACTIVE,
                    'active_slot' => 1,
                    'requested_by_user_id' => $actor->id,
                    'requested_by_operator_id' => $operator->id,
                    // Unusable until the card is claimed: the claim mints the
                    // token the buttons carry and replaces this hash.
                    'action_token_hash' => hash('sha256', 'unissued:'.bin2hex(random_bytes(16))),
                ])->save();
                $this->deliveries->planSupplierLocked($handoff);

                $this->audit->success('starlink-intake', 'intake.supplier_handoff.created', $actor, [
                    'handoff_id' => $handoff->id,
                    'submission_id' => $locked->id,
                    'command_revision' => (int) $locked->command_revision,
                    'reason_code' => $reason,
                    // The length, never the words: free text about a customer.
                    'reason_length' => $reason === Handoff::REASON_OTHER ? mb_strlen($reasonText) : 0,
                    'channel' => $channel,
                ]);

                return $handoff;
            }, 3);
        } catch (SupplierHandoffRefused $refused) {
            throw $this->refuse($actor, $submissionId, $refused->codeName, $refused->reason, $channel);
        } catch (UniqueConstraintViolationException) {
            // Another handoff of this request won the race for the slot.
            throw $this->refuse($actor, $submissionId, 'state_conflict', 'already_with_supplier', $channel);
        }

        $this->deliveries->deliverFor($handoff);

        return $handoff->fresh() ?? $handoff;
    }

    /**
     * Why `create()` would refuse this Operator right now, or null — read
     * without a lock. The Operator bot asks it before it shows the reasons or
     * asks for words, so nobody types a reason for a handoff that cannot
     * happen; `create()` asks the same question again under the lock.
     */
    public function refusalFor(IntakeOperator $operator, IntakeSubmission $submission, int $expectedRevision): ?string
    {
        return $this->creationRefusal($operator, $submission, $expectedRevision, lock: false)[1] ?? null;
    }

    /**
     * Why this Operator may not hand this request off now, or null.
     *
     * @return array{0:string,1:string}|null api code, precise reason
     */
    private function creationRefusal(IntakeOperator $operator, ?IntakeSubmission $submission, int $expectedRevision, bool $lock): ?array
    {
        // Missing, not theirs, and not manageable share one answer.
        if ($submission === null || ! $this->eligibility->ownedBy($operator, $submission)) {
            return ['request_not_found', 'not_owner'];
        }
        if ($submission->status !== IntakeSubmission::STATUS_PENDING) {
            return ['state_conflict', 'not_pending'];
        }
        if ((int) $submission->command_revision !== $expectedRevision) {
            return ['stale_action', 'stale'];
        }
        $state = $this->eligibility->stateRefusal($submission);
        if ($state !== null) {
            return ['state_conflict', $state];
        }
        $drafts = IntakeCompletionDraft::query()->where('submission_id', $submission->id);
        if (($lock ? $drafts->lockForUpdate() : $drafts)->exists()) {
            // An outcome is already staged; finishing it and asking the
            // supplier are two answers to one request.
            return ['state_conflict', 'draft_staged'];
        }
        if (! $this->supplierDestinationReady()) {
            return ['supplier_destination_missing', 'supplier_destination_missing'];
        }

        return null;
    }

    public function supplierDestinationReady(): bool
    {
        return $this->eligibility->supplierDestinationReady();
    }

    /**
     * Whether this chat is writing a supplier «❌» note right now.
     *
     * The dispatcher gives a private line to that note BEFORE any Operator
     * prompt, so an Operator prompt opened beside it would have its answer
     * taken as the supplier's verdict on another request. An abandoned note
     * is released first, exactly as a new «❌» does (`requestNote()`), so a
     * note nobody is writing any more does not refuse anything.
     */
    public function noteOpenIn(string $chatId): bool
    {
        $this->releaseExpiredNoteFor($chatId);

        return Handoff::query()->where('note_prompt_chat_id', $chatId)->where('note_prompt_open', 1)->exists();
    }

    private function refuse(User $actor, int $submissionId, string $code, string $reason, string $channel): SupplierHandoffRefused
    {
        $this->audit->denied('starlink-intake', 'intake.supplier_handoff.denied', $actor, [
            'submission_id' => $submissionId,
            'reason' => $reason,
            'channel' => $channel,
        ]);

        return new SupplierHandoffRefused($code, $reason);
    }

    // ---- the Operator withdraws it ---------------------------------------------------

    /**
     * «إلغاء الإحالة للمورد»: the request's own Operator ends the supplier
     * SUB-TASK. Without it a handoff whose card could never be delivered held
     * the request out of every Operator's hands forever — the bounded retries
     * give up, the handoff stays active, and only a database edit freed it.
     *
     * The request is untouched: its status, command, revision, approval and
     * payload stay exactly as they were, and it is actionable again the
     * moment this commits. Nobody is told — not the requester (an internal
     * correction), not the Operator (who made it and sees the result), and
     * the supplier only through their card, retired after commit.
     *
     * Same authority as creating one, re-checked under the request's row lock
     * and in the same request → handoff order every decision takes, so a «✅»
     * pressed at the same moment and this cannot both win: whichever locks
     * first ends the handoff, and the other finds it ended. The token hash is
     * replaced as well as the state, so no old button carries a live secret.
     * The request need not still be pending — ending a question about a
     * request already finished some other way only tidies up.
     *
     * @throws SupplierHandoffRefused
     */
    public function withdraw(User $actor, IntakeOperator $operator, int $submissionId, int $handoffId, int $expectedRevision, string $channel = self::CHANNEL_WEB): Handoff
    {
        try {
            [$handoff, $writer] = DB::transaction(function () use ($actor, $operator, $submissionId, $handoffId, $expectedRevision, $channel): array {
                $locked = IntakeSubmission::query()->whereKey($submissionId)->lockForUpdate()->first();
                // Request, then handoff: the one lock order.
                $handoff = $locked === null ? null
                    : Handoff::query()->whereKey($handoffId)->where('submission_id', $locked->id)->lockForUpdate()->first();
                $refusal = $this->withdrawalRefusal($operator, $locked, $expectedRevision, $handoff);
                if ($refusal !== null) {
                    throw new SupplierHandoffRefused($refusal[0], $refusal[1]);
                }
                /** @var IntakeSubmission $locked */
                /** @var Handoff $handoff */

                // A supplier mid-way through a «❌» note is told it is moot.
                $writer = $handoff->note_prompt_open === 1 && ! $this->expired($handoff) ? $handoff->note_prompt_chat_id : null;
                $handoff->forceFill([
                    'status' => Handoff::STATUS_CANCELLED,
                    'active_slot' => null,
                    'decided_by_user_id' => $actor->id,
                    'decided_at' => now(),
                    // No button stays a live secret for a question withdrawn.
                    'action_token_hash' => hash('sha256', 'withdrawn:'.bin2hex(random_bytes(16))),
                    'note_prompt_open' => null,
                    'note_prompt_state' => null,
                    'note_prompt_expires_at' => null,
                ])->save();
                $superseded = $this->deliveries->supersedeOwedCardLocked($handoff);

                $this->audit->success('starlink-intake', 'intake.supplier_handoff.withdrawn', $actor, [
                    'handoff_id' => $handoff->id,
                    'submission_id' => $locked->id,
                    'command_revision' => (int) $locked->command_revision,
                    'reason_code' => $handoff->reason_code,
                    'card_superseded' => $superseded > 0,
                    'channel' => $channel,
                ]);

                return [$handoff, $writer];
            }, 3);
        } catch (SupplierHandoffRefused $refused) {
            $this->audit->denied('starlink-intake', 'intake.supplier_handoff.withdraw_denied', $actor, [
                'submission_id' => $submissionId,
                'handoff_id' => $handoffId,
                'reason' => $refused->reason,
                'channel' => $channel,
            ]);
            throw $refused;
        }

        $this->announce($handoff->id, $writer);

        return $handoff->fresh() ?? $handoff;
    }

    /**
     * Why `withdraw()` would refuse this Operator right now, or null — the
     * unlocked preview the Operator bot asks before it offers the
     * confirmation; `withdraw()` asks the same under the lock.
     */
    public function withdrawalRefusalFor(IntakeOperator $operator, IntakeSubmission $submission, int $handoffId, int $expectedRevision): ?string
    {
        $handoff = Handoff::query()->whereKey($handoffId)->where('submission_id', $submission->id)->first();

        return $this->withdrawalRefusal($operator, $submission, $expectedRevision, $handoff)[1] ?? null;
    }

    /** @return array{0:string,1:string}|null api code, precise reason */
    private function withdrawalRefusal(IntakeOperator $operator, ?IntakeSubmission $submission, int $expectedRevision, ?Handoff $handoff): ?array
    {
        if ($submission === null || ! $this->eligibility->ownedBy($operator, $submission)) {
            return ['request_not_found', 'not_owner'];
        }
        if ((int) $submission->command_revision !== $expectedRevision) {
            return ['stale_action', 'stale'];
        }
        if ($handoff === null || ! $handoff->isActive()) {
            // Answered, already withdrawn, or not this request's.
            return ['state_conflict', 'handoff_not_active'];
        }

        return null;
    }

    // ---- the supplier answers «✅» -------------------------------------------------

    /**
     * «✅ تم الدفع» / «✅ تم الحل»: the supplier says the one open question is
     * settled, and that FINISHES the request (owner, 2026-10-04). It used to
     * hand the request back to its Operator for a second completion step and
     * tell the requester «تمت تسوية الدفع» — a payment fact about LEVANT's
     * side of the business, which a requester is never told.
     *
     * One transaction, request then handoff locked (`decideLocked()`): the
     * request is completed `done` through `RequestCompletionService` — the
     * Operator's own boundary, with the supplier as the actor — and the
     * handoff closes with what that completion did (`completion_outcome`).
     * Whichever of this, a withdrawal, an Operator's completion or a second
     * supplier's press locks the request first wins; the others find it
     * decided and change nothing.
     *
     * Nobody else's work is invented. A completion the boundary refuses (no
     * account carries the number, a staged Operator outcome, an approval not
     * settled) writes nothing to the request: the answer is still recorded,
     * and the request goes back to its Operator with the reason. A request
     * that had already finished owes nobody anything.
     *
     * After commit: the supplier's card is retired, the requester is owed
     * their request's ORDINARY completion message (durable, never a word about
     * a payment or the supplier), Data Entry hears about an account that
     * moved, and the Operator is told only when the request came back to them.
     *
     * @return string one of resolved, resolved_returned, decided, unauthorized, invalid
     */
    public function resolve(string $token, string $telegramActor): string
    {
        $completed = null;
        [$code, $handoffId, $writer] = $this->decideLocked($token, function (IntakeSubmission $submission, Handoff $handoff, string $telegramActor) use (&$completed): array {
            // A deadlock retry runs this again: nothing from a rolled-back try survives.
            $completed = null;
            $actor = $this->processors->lockProcessor($telegramActor);
            if ($actor === null) {
                $this->audit->denied('starlink-intake', 'intake.supplier_handoff.callback_denied', null, ['handoff_id' => $handoff->id]);

                return ['unauthorized', null, null];
            }

            // A colleague mid-way through a «❌» note is told it is moot.
            $writer = $handoff->note_prompt_open === 1 && $handoff->note_prompt_chat_id !== $telegramActor
                ? $handoff->note_prompt_chat_id
                : null;

            // While the handoff is still the active one: the completion asks.
            $completion = $this->completion->completeForSupplierLocked($submission, $handoff, $actor);
            $outcome = is_string($completion) ? $completion : Handoff::COMPLETION_REQUEST_COMPLETED;
            $completed = is_string($completion) ? null : $completion;

            $this->close($handoff, Handoff::STATUS_RESOLVED, $actor->id, null, $outcome);
            $this->deliveries->planDecisionLocked($handoff, $submission);
            $this->audit->success('starlink-intake', 'intake.supplier_handoff.resolved', $actor, [
                'handoff_id' => $handoff->id,
                'submission_id' => $submission->id,
                'reason_code' => $handoff->reason_code,
                'completion_outcome' => $outcome,
            ]);

            return [$handoff->returnedToOperator() ? 'resolved_returned' : 'resolved', $handoff->id, $writer];
        }, $telegramActor);

        if (in_array($code, ['resolved', 'resolved_returned'], true) && $handoffId !== null) {
            if ($completed !== null) {
                $this->completion->announceSupplierCompletion($completed);
            }
            $this->announce($handoffId, $writer);
        }

        return $code;
    }

    // ---- the supplier answers «❌», and says why -----------------------------------

    /**
     * Opens the private note the «no» needs. Nothing is decided yet.
     *
     * @return string note_requested, note_open, note_taken, activation_prompt_open, handoff_reason_open, operator_prompt_open, dm_failed, decided, unauthorized, invalid
     */
    public function requestNote(string $token, string $telegramActor): string
    {
        // Before any lock: an abandoned note elsewhere must not hold this
        // chat's one open-note slot, and releasing it inside the transaction
        // below would update another handoff's row while this one is locked.
        $this->releaseExpiredNoteFor($telegramActor);

        try {
            [$code, $handoffId] = $this->decideLocked($token, function (IntakeSubmission $submission, Handoff $handoff, string $telegramActor): array {
                $actor = $this->processors->lockProcessor($telegramActor);
                if ($actor === null) {
                    $this->audit->denied('starlink-intake', 'intake.supplier_handoff.callback_denied', null, ['handoff_id' => $handoff->id]);

                    return ['unauthorized', null, null];
                }
                if ($this->activation->readyPromptFor($telegramActor) !== null) {
                    // One private question at a time: a typed line must answer
                    // exactly one of them.
                    return ['activation_prompt_open', null, null];
                }
                if (OperatorSupplierHandoffFlow::reasonOpenIn($telegramActor)) {
                    // The same person is also an Operator mid-way through a
                    // «سبب آخر»: the note is read first and would take it.
                    return ['handoff_reason_open', null, null];
                }
                if (SupplierTaskOperatorFlow::openIn($telegramActor)) {
                    // …or mid-way through «طلبات المورد»: the same reason.
                    return ['operator_prompt_open', null, null];
                }
                if (SupplierTaskService::noteOpenIn($telegramActor)) {
                    // A supplier task's «❌» reason is open in this chat: a
                    // typed line must answer exactly one of them.
                    return ['note_open', null, null];
                }
                if ($handoff->note_prompt_open === 1 && ! $this->expired($handoff)) {
                    return [$handoff->note_prompt_chat_id === $telegramActor ? 'note_open' : 'note_taken', null, null];
                }
                if (Handoff::query()->where('note_prompt_chat_id', $telegramActor)->where('note_prompt_open', 1)->whereKeyNot($handoff->id)->exists()) {
                    return ['note_open', null, null];
                }

                $handoff->forceFill([
                    'note_prompt_user_id' => $actor->id,
                    'note_prompt_chat_id' => $telegramActor,
                    'note_prompt_open' => 1,
                    'note_prompt_state' => Handoff::PROMPT_SENDING,
                    'note_prompt_expires_at' => now()->addMinutes(self::NOTE_PROMPT_TTL_MINUTES),
                ])->save();
                $this->audit->success('starlink-intake', 'intake.supplier_handoff.note_prompt_opened', $actor, [
                    'handoff_id' => $handoff->id,
                    'submission_id' => $submission->id,
                ]);

                return ['opened', $handoff->id, null];
            }, $telegramActor);
        } catch (UniqueConstraintViolationException) {
            return 'note_open';
        }

        if ($code !== 'opened' || $handoffId === null) {
            return $code;
        }

        $handoff = Handoff::query()->with('submission')->find($handoffId);
        if ($handoff === null || $handoff->submission === null) {
            return 'invalid';
        }
        try {
            $sent = $this->telegram->sendMessageDetailed($telegramActor, $this->copy->notePrompt($handoff, $handoff->submission));
            $ok = $sent->ok && $sent->messageId !== null;
        } catch (Throwable $e) {
            report($e);
            $ok = false;
        }

        return $this->confirmNotePrompt($handoff->id, $telegramActor, $ok) ? 'note_requested' : 'dm_failed';
    }

    /**
     * A private message from a supplier: the note, a cancel, or nothing of ours.
     *
     * @return string|null the reply to send, or null when this chat has no note open
     */
    public function receiveNote(string $chatId, string $text): ?string
    {
        if (preg_match('/^\d{1,32}$/', $chatId) !== 1) {
            return null;
        }
        $open = Handoff::query()->where('note_prompt_chat_id', $chatId)->where('note_prompt_open', 1)->first();
        if ($open === null) {
            return null;
        }
        if ($this->expired($open)) {
            $this->releaseNote($open->id, $chatId, 'expired');

            return $this->copy->noteGone();
        }
        if ($open->note_prompt_state !== Handoff::PROMPT_AWAITING) {
            // The prompt's own delivery is still being confirmed: ask again
            // rather than take a line that raced it.
            return $this->copy->noteInvalid();
        }

        $trimmed = trim($text);
        if (in_array(mb_strtolower($trimmed), self::CANCEL, true)) {
            $this->releaseNote($open->id, $chatId, 'cancelled');

            return $this->copy->noteCancelled();
        }
        if (mb_strlen($trimmed) < SupplierHandoffCopy::NOTE_MIN || mb_strlen($trimmed) > SupplierHandoffCopy::NOTE_MAX) {
            return $this->copy->noteInvalid();
        }
        if (PaymentCardNumberGuard::contains($trimmed)) {
            // Asked again, and nothing of it kept: not the handoff, not the
            // Operator's notice, not the edited card.
            return $this->copy->noteCarriesCard();
        }

        $outcome = DB::transaction(function () use ($open, $chatId, $trimmed): string {
            $submission = IntakeSubmission::query()->whereKey($open->submission_id)->lockForUpdate()->first();
            $handoff = Handoff::query()->whereKey($open->id)->lockForUpdate()->first();
            if ($submission === null || $handoff === null || ! $handoff->isActive()
                || $handoff->note_prompt_open !== 1 || $handoff->note_prompt_chat_id !== $chatId
                || $handoff->note_prompt_state !== Handoff::PROMPT_AWAITING || $this->expired($handoff)) {
                return 'gone';
            }
            $actor = $this->processors->lockProcessor($chatId);
            if ($actor === null) {
                $this->clearPrompt($handoff);
                $this->audit->denied('starlink-intake', 'intake.supplier_handoff.callback_denied', null, ['handoff_id' => $handoff->id]);

                return 'unauthorized';
            }

            $this->close($handoff, Handoff::STATUS_UNRESOLVED, $actor->id, $trimmed);
            $this->deliveries->planDecisionLocked($handoff, $submission);
            $this->audit->success('starlink-intake', 'intake.supplier_handoff.unresolved', $actor, [
                'handoff_id' => $handoff->id,
                'submission_id' => $submission->id,
                'reason_code' => $handoff->reason_code,
                'note_length' => mb_strlen($trimmed),
            ]);

            return 'unresolved';
        }, 3);

        if ($outcome !== 'unresolved') {
            return $outcome === 'unauthorized' ? $this->copy->callbackAnswer('unauthorized') : $this->copy->noteGone();
        }
        $this->announce($open->id, null);

        return $this->copy->noteSaved();
    }

    /**
     * The expired open notes, released: the recovery's pass, so a supplier who
     * walked away does not hold the slot their next «❌» needs.
     */
    public function releaseExpiredNotes(): int
    {
        $ids = Handoff::query()->where('note_prompt_open', 1)->where('note_prompt_expires_at', '<=', now())->pluck('id');
        $released = 0;
        foreach ($ids as $id) {
            $released += $this->releaseNote((int) $id, null, 'expired') ? 1 : 0;
        }

        return $released;
    }

    // ---- shared ---------------------------------------------------------------------

    /**
     * Resolves the token to its handoff, locks the request then the handoff,
     * and runs `$work` only on an ACTIVE handoff whose CURRENT token this is.
     *
     * @param  callable(IntakeSubmission,Handoff,string):array{0:string,1:?int,2:?string}  $work
     * @return array{0:string,1:?int,2:?string} outcome code, handoff id, a chat to tell
     */
    private function decideLocked(string $token, callable $work, string $telegramActor): array
    {
        if (preg_match('/^[A-Za-z0-9_-]{16,64}$/', $token) !== 1 || preg_match('/^\d{1,32}$/', $telegramActor) !== 1) {
            return ['invalid', null, null];
        }
        $hash = hash('sha256', $token);
        $found = Handoff::query()->where('action_token_hash', $hash)->first(['id', 'submission_id']);
        if ($found === null) {
            return ['invalid', null, null];
        }

        return DB::transaction(function () use ($found, $hash, $work, $telegramActor): array {
            $submission = IntakeSubmission::query()->whereKey($found->submission_id)->lockForUpdate()->first();
            $handoff = Handoff::query()->whereKey($found->id)->lockForUpdate()->first();
            if ($submission === null || $handoff === null || $handoff->action_token_hash !== $hash) {
                return ['invalid', null, null];
            }
            if (! $handoff->isActive()) {
                $this->audit->denied('starlink-intake', 'intake.supplier_handoff.callback_stale', null, ['handoff_id' => $handoff->id]);

                return ['decided', null, null];
            }

            return $work($submission, $handoff, $telegramActor);
        }, 3);
    }

    /**
     * The answer, and the slot freed. A «❌» returns the request to its
     * Operator; a «✅» says, in `$completionOutcome`, what it did to it.
     */
    private function close(Handoff $handoff, string $status, int $userId, ?string $note, ?string $completionOutcome = null): void
    {
        $handoff->forceFill([
            'status' => $status,
            'active_slot' => null,
            'decided_by_user_id' => $userId,
            'decided_at' => now(),
            'outcome_note' => $note,
            'completion_outcome' => $completionOutcome,
            'note_prompt_open' => null,
            'note_prompt_state' => null,
            'note_prompt_expires_at' => null,
        ])->save();
    }

    /**
     * After a decision or a withdrawal committed: retire the supplier's card,
     * send the notices (a withdrawal owes none), and tell a supplier who was
     * mid-note that the question is closed.
     */
    private function announce(int $handoffId, ?string $writer): void
    {
        $handoff = Handoff::query()->with('submission')->find($handoffId);
        if ($handoff === null) {
            return;
        }
        if ($handoff->submission !== null) {
            $this->deliveries->retireSupplierCard($handoff, $handoff->submission);
        }
        $this->deliveries->deliverFor($handoff);
        if ($writer !== null) {
            try {
                $this->telegram->sendMessage($writer, $this->copy->noteGone());
            } catch (Throwable $e) {
                report($e);
            }
        }
    }

    private function confirmNotePrompt(int $handoffId, string $chatId, bool $sent): bool
    {
        return DB::transaction(function () use ($handoffId, $chatId, $sent): bool {
            $handoff = Handoff::query()->whereKey($handoffId)->lockForUpdate()->first();
            if ($handoff === null || $handoff->note_prompt_open !== 1 || $handoff->note_prompt_chat_id !== $chatId
                || $handoff->note_prompt_state !== Handoff::PROMPT_SENDING) {
                return false;
            }
            if (! $sent) {
                $this->clearPrompt($handoff);
                $this->audit->error('starlink-intake', 'intake.supplier_handoff.note_prompt_failed', null, ['handoff_id' => $handoff->id]);

                return false;
            }
            $handoff->forceFill(['note_prompt_state' => Handoff::PROMPT_AWAITING])->save();

            return true;
        }, 3);
    }

    private function releaseNote(int $handoffId, ?string $chatId, string $why): bool
    {
        return DB::transaction(function () use ($handoffId, $chatId, $why): bool {
            $handoff = Handoff::query()->whereKey($handoffId)->lockForUpdate()->first();
            if ($handoff === null || $handoff->note_prompt_open !== 1
                || ($chatId !== null && $handoff->note_prompt_chat_id !== $chatId)
                || ($why === 'expired' && ! $this->expired($handoff))) {
                return false;
            }
            $this->clearPrompt($handoff);
            $this->audit->success('starlink-intake', "intake.supplier_handoff.note_prompt_{$why}", null, ['handoff_id' => $handoff->id]);

            return true;
        }, 3);
    }

    /**
     * An expired note must not hold this chat's slot. One statement, run
     * outside any handoff lock — see `requestNote()` — so it never makes a
     * transaction that holds one handoff wait on another. Racing a live note
     * is harmless: only rows already past their expiry match.
     */
    private function releaseExpiredNoteFor(string $chatId): void
    {
        if (preg_match('/^\d{1,32}$/', $chatId) !== 1) {
            return;
        }

        Handoff::query()
            ->where('note_prompt_chat_id', $chatId)
            ->where('note_prompt_open', 1)
            ->where('note_prompt_expires_at', '<=', now())
            ->update(['note_prompt_open' => null, 'note_prompt_state' => null, 'note_prompt_expires_at' => null, 'updated_at' => now()]);
    }

    private function clearPrompt(Handoff $handoff): void
    {
        $handoff->forceFill([
            'note_prompt_open' => null,
            'note_prompt_state' => null,
            'note_prompt_expires_at' => null,
        ])->save();
    }

    private function expired(Handoff $handoff): bool
    {
        return $handoff->note_prompt_expires_at === null || $handoff->note_prompt_expires_at->lte(now());
    }
}
