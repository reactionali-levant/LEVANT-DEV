<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\Lifecycle;

use App\Modules\StarlinkIntake\Models\IntakeCompletionDraft;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\ConversationService;
use App\Modules\StarlinkIntake\Services\IntakeAuthorizationService;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeTelegramClient;
use App\Platform\Audit\AuditLogger;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * The completion card: from the outcome press to إنهاء, for every request type.
 *
 * `OperatorBotService` routes to this and stays what it is — a dispatcher. The
 * card is a small state machine with its own row, its own copy and its own
 * message, and threading it through the dispatcher would have grown the one
 * class every operator interaction already passes through.
 *
 * ## The outcome is STAGED, not applied
 *
 * Pressing «تم الإيقاف» or «لم يتم» used to update the submission and notify the
 * requester on the spot, then offer a note. The owner reversed that: a note
 * written afterwards arrives as a second message about a decision the customer
 * has already read and acted on, so the note opportunity comes first and the
 * customer hears nothing until إنهاء.
 *
 * So `open()` writes the chosen outcome to the draft and changes NOTHING else.
 * The submission stays pending, the account is untouched, and no requester
 * notification exists yet. That is the whole feature.
 *
 * ## One card, three shapes
 *
 * What it offers is decided by what finishing would actually do:
 *
 *   done + a lifecycle request  -> financial status, account note, customer note
 *   not_done                    -> customer note only
 *   no lifecycle effect at all  -> customer note only
 *
 * The second and third are the same shape for different reasons and both are
 * real: «لم يتم الإيقاف» means the operation did not happen, so there is no
 * account to enrich, and offering a financial status there would invite one for
 * something nobody did. A fault has no account effect whatever the outcome.
 *
 * `IntakeCompletionDraft::appliesAccountEffect()` is the single answer, so the
 * card, the keyboard and the finaliser cannot disagree about it.
 *
 * ## What this does NOT decide
 *
 * Authority. Every entry point re-asks `IntakeAuthorizationService`, the same
 * check the direct completion path uses, and this class adds no rule of its
 * own — the actor is the intake operator who could always complete these
 * requests, and this workstream changed what completion does, not who may do
 * it.
 *
 * It also does not finalise. `RequestCompletionService` owns the transaction;
 * this owns the screen leading to it.
 */
final readonly class CompletionCardService
{
    /** The conversation this parks on while waiting for a typed answer. */
    public const COMMAND = 'operator_completion';

    public const STEP_FINANCIAL = 'await_completion_financial';

    public const STEP_NOTE = 'await_completion_account_note';

    /** The message the CUSTOMER receives, held until إنهاء. */
    public const STEP_CUSTOMER = 'await_completion_customer_note';

    /**
     * The same ceiling the request note uses.
     *
     * A note longer than this is refused rather than cut: it is the operator's
     * own words, and a truncated one is something the next reader takes as
     * finished when it is not.
     */
    public const FIELD_LIMIT = 2000;

    public function __construct(
        private ConversationService $conversations,
        private IntakeAuthorizationService $authorization,
        private CompletionCardPresenter $presenter,
        private CompletionCardCopy $copy,
        private IntakeTelegramClient $telegram,
        private AuditLogger $audit,
    ) {}

    /**
     * Stage an outcome and draw the card.
     *
     * Returns true when a card is established and the caller may retire the
     * original request keyboard — which is the ordering that matters: the
     * buttons come off only once there is durable state and a usable card to
     * replace them with, so a Telegram failure cannot leave an operator with
     * neither.
     *
     * False means nothing was staged and the original message must keep its
     * buttons.
     *
     * @param  string  $targetStatus  the outcome pressed, not yet applied
     * @param  int|null  $originMessageId  the Operator's own request message,
     *                                     so its keyboard can be retired
     * @param  int  $expectedRevision  the request type's revision the pressed
     *                                 button was drawn at (0 for a request
     *                                 never converted, and for the older
     *                                 buttons that carry none)
     */
    public function open(
        IntakeOperator $operator,
        string $chatId,
        IntakeSubmission $submission,
        string $targetStatus,
        ?int $originMessageId = null,
        int $expectedRevision = 0,
    ): bool {
        if (! in_array($targetStatus, [IntakeSubmission::STATUS_DONE, IntakeSubmission::STATUS_NOT_DONE], true)) {
            return false;
        }

        /*
         * Staged under the submission's row lock — the same lock a conversion
         * and the finaliser take — so the three serialise. Without it a
         * conversion could change the request's type between the checks below
         * and the draft being written, leaving an outcome staged for a type the
         * request no longer is.
         *
         * Refused, and told apart for the operator:
         *   finished           already finalised; re-opening would enrich a
         *                      closed request
         *   stale              the request's type changed since this button
         *                      was drawn — a «إعادة تفعيل» button must never
         *                      complete what is now a «عطل»
         *   awaiting_approval  a Supervisor has not approved it (or refused
         *                      it); the approval gate is a domain rule, and a
         *                      button surviving on a phone is not approval
         */
        $staged = DB::transaction(function () use ($submission, $targetStatus, $chatId, $originMessageId, $expectedRevision): IntakeCompletionDraft|string {
            $locked = IntakeSubmission::query()->whereKey($submission->getKey())->lockForUpdate()->first();
            if ($locked === null || $locked->status !== IntakeSubmission::STATUS_PENDING) {
                return 'finished';
            }
            if ((int) $locked->command_revision !== $expectedRevision) {
                return 'stale';
            }
            if (! $locked->isOperatorActionable()) {
                return $locked->hasActiveSupplierHandoff() ? 'awaiting_supplier' : 'awaiting_approval';
            }

            $draft = $this->draftFor($locked, $chatId);

            /*
             * The outcome is re-stageable, and deliberately so.
             *
             * An operator who pressed «تم الإيقاف» and then realised it was «لم
             * يتم» presses the other button; the draft is reused by
             * `submission_id`, the target is overwritten and everything they
             * typed survives. Losing a half-written note to a corrected press
             * is exactly the small betrayal that stops people trusting the
             * tool.
             *
             * It also rescues a draft created before staging existed: its null
             * target is filled by pressing the outcome again.
             */
            $draft->target_status = $targetStatus;
            $draft->operator_telegram_id = $chatId;
            if ($originMessageId !== null) {
                $draft->origin_chat_id = $chatId;
                $draft->origin_message_id = $originMessageId;
            }
            $draft->saveQuietly();

            return $draft;
        }, 3);

        if (is_string($staged)) {
            $this->telegram->sendMessage($chatId, match ($staged) {
                'stale' => $this->copy->requestChanged(),
                'awaiting_approval' => $this->copy->awaitingApproval(),
                'awaiting_supplier' => $this->copy->awaitingSupplier(),
                default => $this->copy->alreadyFinished(),
            });

            return false;
        }

        $draft = $staged;
        $submission = $submission->fresh() ?? $submission;

        /*
         * Staged is not completed, and the audit trail says which.
         *
         * `intake.request.completed` is written by the finaliser and only once
         * the transaction commits. Writing it here — or reusing it — would put
         * a completion in the log for a request that is still pending and might
         * never be finished at all.
         */
        $this->audit->success('starlink-intake', 'intake.request.outcome_staged', $operator->user, [
            'submission_id' => $submission->getKey(),
            'reference' => $submission->reference,
            'command' => $submission->command,
            'target_status' => $targetStatus,
        ]);

        // Any half-typed answer is abandoned: the operator went back to the
        // card, so the question they were being asked is no longer open.
        $this->conversations->cancel($chatId);
        $this->presenter->render($chatId, $submission, $draft->fresh());

        /*
         * Established only if the card is actually on screen.
         *
         * `card_message_id` is written by the presenter when a send or an edit
         * succeeded. Reporting success without it would let the caller strip
         * the original keyboard while the operator is looking at a chat with no
         * card in it — no buttons, no way forward, and a request that is still
         * pending.
         */
        return $draft->fresh()->card_message_id !== null;
    }

    /** `cf:fin:` / `cf:note:` / `cf:cust:` — ask for the field, on the same card. */
    public function ask(IntakeOperator $operator, string $chatId, IntakeSubmission $submission, string $field): void
    {
        $draft = $this->draftFor($submission, $chatId);

        [$step, $prompt] = match ($field) {
            'fin' => [self::STEP_FINANCIAL, $this->copy->financialPrompt()],
            'cust' => [self::STEP_CUSTOMER, $this->copy->customerNotePrompt()],
            default => [self::STEP_NOTE, $this->copy->accountNotePrompt()],
        };

        $this->conversations->startWith($chatId, self::COMMAND, $step, ['submission_id' => $submission->id]);
        $this->presenter->render($chatId, $submission, $draft, $prompt);
    }

    /**
     * The operator's typed answer to whichever field was asked for.
     *
     * Returns false when the text is not an answer to this card, so the
     * dispatcher can go on treating it as an ordinary message.
     */
    public function capture(IntakeOperator $operator, string $chatId, string $step, int $submissionId, string $text): bool
    {
        $submission = IntakeSubmission::find($submissionId);
        if ($submission === null || ! $this->authorization->operatorMayWork($operator, $submission)) {
            $this->conversations->complete($chatId);

            return false;
        }

        $value = trim($text);
        if (mb_strlen($value) > self::FIELD_LIMIT) {
            // Refused, not cut, and the prompt stays open so the answer can be
            // shortened rather than retyped from the beginning.
            $this->telegram->sendMessage($chatId, $this->copy->refused('النص أطول من '.self::FIELD_LIMIT.' حرفاً.'));

            return true;
        }

        $draft = $this->draftFor($submission, $chatId);
        match ($step) {
            self::STEP_FINANCIAL => $draft->financial_status = $value,
            self::STEP_CUSTOMER => $draft->customer_note = $value,
            default => $draft->account_note = $value,
        };
        $draft->saveQuietly();

        $this->conversations->complete($chatId);
        $this->presenter->render($chatId, $submission, $draft->fresh());

        return true;
    }

    public function draftFor(IntakeSubmission $submission, string $chatId): IntakeCompletionDraft
    {
        $existing = IntakeCompletionDraft::query()->where('submission_id', $submission->getKey())->first();
        if ($existing !== null) {
            return $existing;
        }

        $draft = new IntakeCompletionDraft;
        $draft->forceFill([
            'submission_id' => $submission->getKey(),
            'operator_telegram_id' => $chatId,
        ]);

        try {
            $draft->save();
        } catch (QueryException $e) {
            // Two presses arriving together. The unique index is the guarantee;
            // both callers end up holding the one row.
            $found = IntakeCompletionDraft::query()->where('submission_id', $submission->getKey())->first();
            if ($found === null) {
                throw $e;
            }

            return $found;
        }

        return $draft;
    }
}
