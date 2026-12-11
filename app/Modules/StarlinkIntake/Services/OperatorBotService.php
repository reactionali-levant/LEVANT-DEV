<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services;

use App\Modules\StarlinkIntake\Models\IntakeCompletionDraft;
use App\Modules\StarlinkIntake\Models\IntakeConversation;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Models\IntakeSubmissionConversion;
use App\Modules\StarlinkIntake\Services\Claim\RequestClaimService;
use App\Modules\StarlinkIntake\Services\Claim\RequestOfferCards;
use App\Modules\StarlinkIntake\Services\Claim\RequestOwnershipReleaseService;
use App\Modules\StarlinkIntake\Services\Conversion\OperatorConversionFlow;
use App\Modules\StarlinkIntake\Services\Conversion\RequestConversionCopy;
use App\Modules\StarlinkIntake\Services\Lifecycle\CompletionCardCopy;
use App\Modules\StarlinkIntake\Services\Lifecycle\CompletionCardService;
use App\Modules\StarlinkIntake\Services\Lifecycle\RequestCompletionService;
use App\Modules\StarlinkIntake\Services\Lifecycle\RequestStatusNotifier;
use App\Modules\StarlinkIntake\Services\StopDueReminder\StopDueReminderService;
use App\Modules\StarlinkIntake\Services\SupplierHandoff\OperatorSupplierHandoffFlow;
use App\Modules\StarlinkIntake\Services\SupplierTask\SupplierTaskOperatorFlow;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeMessageCatalog;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeTelegramClient;
use App\Modules\StarlinkIntake\Services\Telegram\OperatorCardKeyboard;
use App\Platform\Audit\AuditLogger;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Log;

/**
 * Operator side of the intake bot: internal staff manage submission status/note
 * from Telegram via inline buttons. Every action is authorised against the
 * operator's owned parties (admins act on all) and goes through the same
 * SubmissionStatusService — and audit row — as the SPA.
 */
final class OperatorBotService
{
    private const REQUEST_PREFIXES = ['/طلب', '/req'];

    private const NOTE_PREFIXES = ['/ملاحظة', '/note'];

    private const MY_REQUESTS = ['/طلباتي', '/mine'];

    /** «طلبات المورد»: ask the supplier to pay an account or add a card to it. */
    private const SUPPLIER_TASKS = ['/مورد', 'طلبات المورد', '/supplier'];

    private const SKIP_NOTE_TRIGGERS = ['/تخطي', 'تخطي', '/skip'];

    private const HELP_TRIGGERS = ['مساعدة', '/help', '/start', 'help'];

    private const SKIP_TRIGGERS = ['/تخطي', 'تخطي', '/skip', '/الغاء', '/إلغاء', '/cancel'];

    private const NOTE_COMMAND = 'operator_note';

    private const NOTE_STEP = 'await_note';

    private const MAX_PENDING = 10;

    public function __construct(
        private readonly ConversationService $conversations,
        private readonly IntakeMessageCatalog $messages,
        private readonly IntakeTelegramClient $telegram,
        private readonly SubmissionStatusService $statuses,
        private readonly AuditLogger $audit,
        private readonly IntakeRoutingService $routing,
        private readonly IntakeAuthorizationService $authorization,
        private readonly CompletionCardService $completionCard,
        private readonly RequestCompletionService $completion,
        private readonly RequestStatusNotifier $requesterNotices,
        private readonly CompletionCardCopy $completionCopy,
        private readonly OperatorConversionFlow $conversionFlow,
        private readonly OperatorCardKeyboard $keyboards,
        private readonly RequestConversionCopy $conversionCopy,
        private readonly OperatorSupplierHandoffFlow $handoffFlow,
        private readonly SupplierTaskOperatorFlow $taskFlow,
        private readonly StopDueReminderService $stopDueReminders,
        private readonly RequestClaimService $claims,
        private readonly RequestOfferCards $offers,
        private readonly RequestOwnershipReleaseService $releases,
        private readonly OperatorHierarchyScopeResolver $operatorScope,
    ) {}

    public function handleMessage(IntakeOperator $operator, string $chatId, string $text): void
    {
        $lower = mb_strtolower($text);

        if (in_array($lower, self::HELP_TRIGGERS, true)) {
            $this->telegram->sendMessage($chatId, $this->messages->operatorHelp());

            return;
        }

        if (in_array($lower, self::SKIP_TRIGGERS, true)) {
            $open = $this->conversations->current($chatId);
            // «تخطي» at a supplier task's optional note skips the NOTE, as
            // its «بدون ملاحظة» button does — not the whole request.
            if (in_array($lower, self::SKIP_NOTE_TRIGGERS, true) && $this->taskFlow->skipsNote($open)) {
                /** @var IntakeConversation $open */
                $this->taskFlow->skipNote($chatId, $open);

                return;
            }
            // A cancelled flow says what it cancelled: the generic reply
            // speaks of a request and a draft, which would read as though the
            // request itself had gone.
            $this->conversations->cancel($chatId);
            $this->telegram->sendMessage($chatId, match ($open?->command) {
                OperatorSupplierHandoffFlow::COMMAND => $this->handoffFlow->cancelledReply(),
                SupplierTaskOperatorFlow::COMMAND => $this->taskFlow->cancelledReply(),
                default => $this->messages->cancelled(),
            });

            return;
        }
        if (in_array($lower, self::SUPPLIER_TASKS, true)) {
            $this->taskFlow->start($operator, $chatId);

            return;
        }
        if (in_array($text, self::MY_REQUESTS, true)) {
            $this->listPending($operator, $chatId);

            return;
        }
        foreach (self::REQUEST_PREFIXES as $prefix) {
            if (str_starts_with($text, $prefix)) {
                $this->showRequest($operator, $chatId, mb_substr($text, mb_strlen($prefix)));

                return;
            }
        }
        foreach (self::NOTE_PREFIXES as $prefix) {
            if (str_starts_with($text, $prefix)) {
                $this->startNoteForReference($operator, $chatId, mb_substr($text, mb_strlen($prefix)));

                return;
            }
        }

        // A free-text message while a note capture is active = the note.
        $conversation = $this->conversations->current($chatId);

        /*
         * An answer to the completion card, before the ordinary note branch.
         *
         * Both park on a conversation and both are free text; only the command
         * says which question was asked. Checking the note first would capture
         * a financial status as a customer-facing note — the one mix-up this
         * whole separation exists to prevent.
         */
        if ($conversation !== null && $conversation->command === CompletionCardService::COMMAND) {
            $captured = $this->completionCard->capture(
                $operator,
                $chatId,
                (string) $conversation->step,
                (int) ($conversation->collected['submission_id'] ?? 0),
                $text,
            );
            if ($captured) {
                return;
            }
        }

        // The reason for a conversion «تحويل الطلب» the operator started.
        if ($conversation !== null && $conversation->command === OperatorConversionFlow::COMMAND) {
            $this->conversionFlow->captureReason($operator, $chatId, $conversation, $text);

            return;
        }

        // The «سبب آخر» words for a «إحالة للمورد» the operator started.
        if ($conversation !== null && $conversation->command === OperatorSupplierHandoffFlow::COMMAND) {
            $this->handoffFlow->captureReason($operator, $chatId, $conversation, $text);

            return;
        }

        // The device, then the note, of a «طلبات المورد» the operator started.
        if ($conversation !== null && $conversation->command === SupplierTaskOperatorFlow::COMMAND) {
            $this->taskFlow->captureText($operator, $chatId, $conversation, $text);

            return;
        }

        if ($conversation !== null && $conversation->command === self::NOTE_COMMAND) {
            $this->captureNote($operator, $chatId, $conversation, $text);

            return;
        }

        $this->telegram->sendMessage($chatId, $this->messages->operatorHelp());
    }

    /** @param array<string,mixed> $callbackQuery */
    public function handleCallback(array $callbackQuery): void
    {
        $id = (string) ($callbackQuery['id'] ?? '');
        if ($id === '') {
            return;
        }
        $fromId = isset($callbackQuery['from']['id']) ? (string) $callbackQuery['from']['id'] : '';
        $chatId = isset($callbackQuery['message']['chat']['id'])
            ? (string) $callbackQuery['message']['chat']['id']
            : $fromId;

        $operator = $this->activeOperator($fromId);
        if ($operator === null) {
            $this->telegram->answerCallbackQuery($id, 'غير مصرّح');

            return;
        }

        $data = (string) ($callbackQuery['data'] ?? '');
        $pressedMessageId = isset($callbackQuery['message']['message_id']) ? (int) $callbackQuery['message']['message_id'] : null;

        // «📌 حجز الطلب». The claim service decides, under the row lock.
        $claimed = RequestOfferCards::submissionIdFrom($data);
        if ($claimed !== null) {
            $this->handleClaim($operator, $chatId, $id, $claimed, $pressedMessageId);

            return;
        }

        // The completion card's own buttons, before the status parser: they
        // share this handler but not its `st:` shape.
        if (str_starts_with($data, 'cf:')) {
            $this->handleCompletionCard($operator, $chatId, $id, $data);

            return;
        }

        // «تحويل الطلب». The flow authorises every action itself.
        if ($this->conversionFlow->handles($data)) {
            $this->conversionFlow->handleCallback(
                $operator,
                $chatId,
                $id,
                $data,
                isset($callbackQuery['message']['message_id']) ? (int) $callbackQuery['message']['message_id'] : null,
            );

            return;
        }

        // «إحالة للمورد». The flow authorises every action itself, and only
        // `SupplierHandoffService` writes.
        if ($this->handoffFlow->handles($data)) {
            $this->handoffFlow->handleCallback(
                $operator,
                $chatId,
                $id,
                $data,
                isset($callbackQuery['message']['message_id']) ? (int) $callbackQuery['message']['message_id'] : null,
            );

            return;
        }

        // «طلبات المورد». The flow binds every button to its own screen, and
        // only `SupplierTaskService` writes.
        if ($this->taskFlow->handles($data)) {
            $this->taskFlow->handleCallback(
                $operator,
                $chatId,
                $id,
                $data,
                isset($callbackQuery['message']['message_id']) ? (int) $callbackQuery['message']['message_id'] : null,
            );

            return;
        }

        [$status, $submissionId, $revision] = $this->parseCallback($data);
        if ($status === null) {
            $this->telegram->answerCallbackQuery($id);

            return;
        }

        $submission = IntakeSubmission::find($submissionId);
        if ($submission === null || ! $this->authorization->operatorCanManage($operator, $submission)) {
            // A valid operator reaching for a submission outside their parties
            // is an anomaly worth recording.
            $this->audit->denied('starlink-intake', 'intake.submission.callback_denied', $operator->user, [
                'submission_id' => $submissionId,
                'operator_id' => $operator->id,
            ]);
            $this->telegram->answerCallbackQuery($id, $this->messages->operatorForbidden());

            return;
        }
        // Their Classification, not their request: claimed by somebody else,
        // or nobody's until it is claimed (owner, 2026-10-22).
        if ($this->refusedAsNotOwner($operator, $submission, $id)) {
            return;
        }

        // A New Activation is not Operator work (2026-10-16) and its terminal
        // decision belongs to Billing. This guard is server-side so even a
        // stale historical button cannot mutate state.
        if ($submission->command === 'new_activation') {
            $this->audit->denied('starlink-intake', 'intake.submission.callback_denied', $operator->user, [
                'submission_id' => $submission->id,
                'operator_id' => $operator->id,
                'reason' => 'billing_owned_new_activation',
            ]);
            $message = $submission->status === IntakeSubmission::STATUS_PENDING
                ? $this->messages->operatorActivationActive()
                : $this->messages->approvalAlreadyHandled();
            $this->telegram->answerCallbackQuery($id, $message);

            return;
        }

        /*
         * Every outcome, every request type: STAGE it and open the card.
         *
         * Nothing is written to the submission here and the requester is told
         * nothing. The owner's rule is that the note opportunity comes before
         * the customer hears anything — a note attached afterwards arrives as a
         * second message about a decision the person has already read and acted
         * on.
         *
         * `open()` returns false only when there is no usable card: the request
         * is already finished, or Telegram would not render one. In that case
         * the original keyboard deliberately stays where it is, so the operator
         * is never left with no buttons AND no card.
         */
        /*
         * A live activation workflow still refuses an outcome.
         *
         * The guard used to live inside `SubmissionStatusService::change()`,
         * which this path called and no longer does — staging writes no status,
         * so nothing would have thrown. Moving it here keeps the rule where it
         * always applied: while Billing's workflow owns the account, an
         * operator's outcome is not the one that decides.
         *
         * `operatorKeyboard()` already omits the buttons in that state; this is
         * the server-side half, so a stale button cannot stage anything either.
         */
        if ($submission->activeActivationJob()->exists()) {
            $this->telegram->answerCallbackQuery($id, $this->messages->operatorActivationActive());

            return;
        }

        $originMessageId = isset($callbackQuery['message']['message_id'])
            ? (int) $callbackQuery['message']['message_id']
            : null;

        if (! $this->completionCard->open($operator, $chatId, $submission, $status, $originMessageId, $revision)) {
            $this->telegram->answerCallbackQuery($id);

            return;
        }

        $this->telegram->answerCallbackQuery($id, '✅');

        // Only now: there is durable state and a card on screen to replace them.
        $this->retireOriginalKeyboard($chatId, $originMessageId, $submission, $status);
    }

    /**
     * Take the buttons off the Operator's own request message, and say why.
     *
     * The owner's second pain: after handling a batch, every original card
     * still carried its action keyboard and an operator scrolling the chat
     * could not tell which ones they had already dealt with.
     *
     * ## Ordering is the safety property
     *
     * Called only after `open()` reported a card established — meaning the
     * outcome is durably staged AND the completion card rendered. Stripping the
     * keyboard first would mean a Telegram failure leaves the operator with no
     * action buttons, no card, and a request still sitting pending.
     *
     * ## Edited, not just stripped
     *
     * `editMessageText` replaces the body as well as the keyboard, so the card
     * reads «⏳ تم اختيار الإجراء … بانتظار الإنهاء» instead of looking like a
     * request whose buttons mysteriously vanished. A failure here changes
     * nothing that matters: the staged outcome is in the database and the
     * completion card is the surface the operator is actually using.
     *
     * Scope is deliberately the acting operator's own message. Other operators'
     * copies of the same request are left alone — chasing them would need a
     * cross-recipient message registry, which is a different piece of work.
     */
    private function retireOriginalKeyboard(
        string $chatId,
        ?int $messageId,
        IntakeSubmission $submission,
        string $status,
    ): void {
        if ($messageId === null) {
            return;
        }

        $edited = $this->telegram->editMessageText(
            $chatId,
            $messageId,
            $this->completionCopy->originalStaged($submission, $status),
            null,
        );

        if ($edited->ok) {
            return;
        }

        /*
         * The body could not be replaced — an old message, a different content
         * type, a transport failure. Fall back to removing the keyboard alone,
         * which is the part that actually misleads: a button that still looks
         * pressable on a request somebody already handled.
         */
        $this->telegram->editMessageReplyMarkupDetailed($chatId, $messageId);
    }

    /**
     * Close both cards once the completion has committed.
     *
     * Presentation only, and after the fact. Nothing here can undo a committed
     * completion and nothing here is allowed to try: the requester has already
     * been told, and a failed edit is a cosmetic problem on the operator's
     * screen rather than a business one.
     *
     * The completion card is edited into a compact summary with no buttons
     * rather than being left with a live إنهاء above a new "تم إنهاء" message.
     * If Telegram refuses the edit, `finished()` is posted instead so the
     * operator still gets an acknowledgement.
     */
    private function afterFinish(IntakeOperator $operator, string $chatId, IntakeSubmission $submission): void
    {
        $draft = IntakeCompletionDraft::query()->where('submission_id', $submission->getKey())->first();
        $cardMessageId = $draft?->card_message_id;
        $originChatId = $draft?->origin_chat_id;
        $originMessageId = $draft?->origin_message_id;

        $outcome = $this->completion->finish($operator, $chatId, $submission);
        if ($outcome === null) {
            return;
        }

        $fresh = $outcome->submission;

        if ($cardMessageId !== null) {
            $summary = $this->completionCopy->finalCard($fresh, $outcome->status, $fresh->note);
            $edited = $this->telegram->editMessageText($chatId, (int) $cardMessageId, $summary, null);
            if (! $edited->ok) {
                $this->telegram->sendMessage($chatId, $this->completionCopy->finished($fresh));
            }
        } else {
            $this->telegram->sendMessage($chatId, $this->completionCopy->finished($fresh));
        }

        // And the original request card, so a scroll back through the chat
        // shows a finished request rather than a staged one.
        if ($originChatId !== null && $originMessageId !== null) {
            $this->telegram->editMessageText(
                (string) $originChatId,
                (int) $originMessageId,
                $this->completionCopy->originalFinished($fresh, $outcome->status),
                null,
            );
        }
    }

    /**
     * DM assigned operators a new request with action buttons.
     *
     * Never for a type that is not Operator work: a New Activation's approval
     * sent every Operator of the Classification a card with copy buttons
     * «for visibility», which read as their work (owner, 2026-10-16).
     */
    public function notifyNewSubmission(IntakeSubmission $submission): void
    {
        $submission->refresh();
        if (! IntakeSubmission::isOperatorWork((string) $submission->command)) {
            return;
        }
        $this->releaseIneligibleOwner($submission);

        // A stop close to its due date carries its first warning on the
        // Operator card. The #72 Operator-work guard stays first.
        $warned = $this->stopDueReminders->remindWith($submission);

        // Nobody's yet — several Operators serve it: each is offered the
        // claim card, recorded so the others can be retired once one claims.
        // Those the warning reached already hold one (`StopDueReminderService`
        // records it).
        if ($submission->owner_operator_id === null) {
            $this->offers->offerToEligible($submission, except: $warned);

            return;
        }

        foreach ($this->notificationRecipientsForSubmission($submission) as $operator) {
            if (in_array((int) $operator->id, $warned, true)) {
                continue;
            }
            $sent = $this->telegram->sendMessage(
                $operator->telegram_id,
                $this->messages->operatorCard($submission),
                null,
                $this->operatorKeyboard($submission, $operator),
            );

            if ($sent === false) {
                Log::warning('intake.operator_notification.failed', [
                    'submission_id' => $submission->id,
                    'reference' => $submission->reference,
                    'operator_id' => $operator->id,
                    'operator_telegram_id' => $operator->telegram_id,
                    'command' => $submission->command,
                ]);
            }
        }
    }

    /**
     * The Classification Supervisor decided an Operator's conversion.
     *
     * Every Operator the request would be handed to — and the converter,
     * whoever they are — hears the decision above the request as it NOW is:
     * its new type after an approval, its previous type after a rejection,
     * with buttons drawn for the current revision. Never silent: an Operator
     * who proposed a change learns what became of it. The requester is not
     * told either way.
     */
    public function notifyConversionDecided(IntakeSubmission $submission, IntakeSubmissionConversion $conversion, bool $approved): void
    {
        $submission->refresh();
        $this->releaseIneligibleOwner($submission);
        $conversion->loadMissing('decision', 'convertedByOperator.user');
        $text = $this->conversionCopy->decided($submission, $conversion, $approved, $conversion->decision?->reason)
            ."\n\n".$this->messages->operatorCard($submission);

        // A near-due warning owed now rides above this same conversion message.
        $warned = $this->stopDueReminders->remindWith($submission, $text);

        // Released while the Supervisor decided: offered again, with the
        // decision above it.
        if ($submission->owner_operator_id === null) {
            $this->offers->offerToEligible(
                $submission,
                $this->conversionCopy->decided($submission, $conversion, $approved, $conversion->decision?->reason),
                $warned,
            );

            return;
        }

        $recipients = $this->notificationRecipientsForSubmission($submission);
        $converter = $conversion->convertedByOperator;
        if ($converter !== null && $this->canNotify($converter) && $this->authorization->operatorMayWork($converter, $submission)) {
            $recipients = $recipients->push($converter)->unique('id')->values();
        }

        foreach ($recipients as $operator) {
            if (in_array((int) $operator->id, $warned, true)) {
                continue;
            }
            $sent = $this->telegram->sendMessage($operator->telegram_id, $text, null, $this->operatorKeyboard($submission, $operator));
            if ($sent === false) {
                Log::warning('intake.operator_notification.failed', [
                    'submission_id' => $submission->id,
                    'reference' => $submission->reference,
                    'operator_id' => $operator->id,
                    'event' => $approved ? 'conversion_approved' : 'conversion_rejected',
                ]);
            }
        }
    }

    /**
     * Who hears about a request that has an owner: its owner, and only them
     * (owner, 2026-10-22). It used to be every Operator of the Classification
     * as well, each with working buttons — which is exactly the shared queue
     * explicit ownership replaced. An unowned request is offered instead
     * (`RequestOfferCards`). A historical row with no Classification falls back
     * to its owner, as `operatorsForSubmission()` always did.
     *
     * @return Collection<int,IntakeOperator>
     */
    private function notificationRecipientsForSubmission(IntakeSubmission $submission)
    {
        $submission->loadMissing('ownerOperator.user');

        $owner = $submission->ownerOperator;

        return collect($owner === null ? [] : [$owner])
            ->filter(fn (IntakeOperator $operator): bool => $this->canNotify($operator)
                && $this->authorization->operatorCanManage($operator, $submission))
            ->values();
    }

    private function canNotify(IntakeOperator $operator): bool
    {
        $operator->loadMissing('user');

        return $operator->is_active
            && $operator->user !== null
            && $operator->user->disabled_at === null
            && preg_match('/^\d{1,32}$/', $operator->telegram_id) === 1;
    }

    /**
     * `/طلباتي`: the requests that are theirs, then the unowned ones of their
     * Classifications they may claim — so a missed offer is never lost. Each
     * list is bounded, and nothing of a Classification they do not serve.
     */
    private function listPending(IntakeOperator $operator, string $chatId): void
    {
        $pending = $this->pendingForOperator($operator);
        $claimable = $this->claimableForOperator($operator);

        if ($pending->isEmpty() && $claimable->isEmpty()) {
            $this->telegram->sendMessage($chatId, $this->messages->operatorNoPending());

            return;
        }
        if ($pending->isNotEmpty()) {
            $this->telegram->sendMessage($chatId, $this->messages->operatorMineHeader());
            foreach ($pending as $submission) {
                $this->telegram->sendMessage($chatId, $this->messages->operatorCard($submission), null, $this->operatorKeyboard($submission, $operator));
            }
        }
        if ($claimable->isNotEmpty()) {
            $this->telegram->sendMessage($chatId, $this->messages->operatorClaimableHeader());
            foreach ($claimable as $submission) {
                $this->offers->offer($operator, $submission);
            }
        }
    }

    private function showRequest(IntakeOperator $operator, string $chatId, string $reference): void
    {
        $reference = strtoupper(trim($reference));
        if ($reference === '') {
            $this->telegram->sendMessage($chatId, $this->messages->operatorRequestUsage());

            return;
        }

        $submission = IntakeSubmission::where('reference', $reference)->first();
        if ($submission === null || ! $this->authorization->operatorCanManage($operator, $submission)) {
            $this->telegram->sendMessage($chatId, $this->messages->operatorNotFound());

            return;
        }
        if (! IntakeSubmission::isOperatorWork((string) $submission->command)) {
            $this->telegram->sendMessage($chatId, $this->messages->operatorNotOperatorWork());

            return;
        }

        // Another Operator's open request: not its details, not a card — the
        // claim took them off the other phones. A finished one reads as before.
        if ($submission->status === IntakeSubmission::STATUS_PENDING
            && $submission->owner_operator_id !== null
            && (int) $submission->owner_operator_id !== (int) $operator->id) {
            $this->telegram->sendMessage($chatId, $this->messages->claimTakenByAnother());

            return;
        }
        // Nobody's and claimable: the claim card, recorded like any offer.
        if ($submission->owner_operator_id === null && $submission->isOperatorActionable()) {
            $this->offers->offer($operator, $submission);

            return;
        }

        $this->telegram->sendMessage($chatId, $this->messages->operatorCard($submission), null, $this->operatorKeyboard($submission, $operator));
    }

    private function startNoteForReference(IntakeOperator $operator, string $chatId, string $reference): void
    {
        $reference = strtoupper(trim($reference));
        if ($reference === '') {
            $this->telegram->sendMessage($chatId, $this->messages->operatorNoteUsage());

            return;
        }

        $submission = IntakeSubmission::where('reference', $reference)->first();
        if ($submission === null || ! $this->authorization->operatorCanManage($operator, $submission)) {
            $this->telegram->sendMessage($chatId, $this->messages->operatorNotFound());

            return;
        }
        if (! IntakeSubmission::isOperatorWork((string) $submission->command)) {
            $this->telegram->sendMessage($chatId, $this->messages->operatorNotOperatorWork());

            return;
        }
        if (! $this->authorization->operatorMayWork($operator, $submission)) {
            $this->telegram->sendMessage($chatId, $submission->owner_operator_id === null ? $this->messages->claimFirst() : $this->messages->claimTakenByAnother());

            return;
        }

        $this->conversations->startWith($chatId, self::NOTE_COMMAND, self::NOTE_STEP, ['submission_id' => $submission->id]);
        $this->telegram->sendMessage($chatId, $this->messages->operatorNotePrompt($submission));
    }

    /**
     * `cf:fin:` / `cf:note:` / `cf:done:` — the completion card's buttons.
     *
     * Authority is re-checked here exactly as it is for `st:`, and for the same
     * reason: a callback carries whatever the sender chose to send, and the
     * card being on their screen is not evidence they may act on this request.
     */
    private function handleCompletionCard(IntakeOperator $operator, string $chatId, string $callbackId, string $data): void
    {
        $parts = explode(':', $data);
        $action = $parts[1] ?? '';
        $submission = IntakeSubmission::find((int) ($parts[2] ?? 0));

        if ($submission === null || ! $this->authorization->operatorCanManage($operator, $submission)) {
            $this->audit->denied('starlink-intake', 'intake.submission.callback_denied', $operator->user, [
                'submission_id' => $parts[2] ?? null,
                'operator_id' => $operator->id,
            ]);
            $this->telegram->answerCallbackQuery($callbackId, $this->messages->operatorForbidden());

            return;
        }
        if ($this->refusedAsNotOwner($operator, $submission, $callbackId)) {
            return;
        }
        // A completion card drawn for a New Activation before it stopped being
        // Operator work opens no prompt; the outcome it would stage is refused
        // further down anyway, and a prompt that goes nowhere is a lie.
        if (! IntakeSubmission::isOperatorWork((string) $submission->command)) {
            $this->audit->denied('starlink-intake', 'intake.submission.callback_denied', $operator->user, [
                'submission_id' => $submission->id,
                'operator_id' => $operator->id,
                'reason' => 'not_operator_work',
            ]);
            $this->telegram->answerCallbackQuery($callbackId, $this->messages->operatorNotOperatorWork());

            return;
        }

        match ($action) {
            'fin', 'note', 'cust' => $this->completionCard->ask($operator, $chatId, $submission, $action),
            /*
             * إنهاء is the ONE finalisation, and it no longer opens a prompt
             * afterwards.
             *
             * The customer-facing note is captured on the card BEFORE this, so
             * by the time the transaction commits there is nothing left to ask
             * — and the requester's single completion notice carries it. The
             * old flow finalised here and then asked for a note, which is
             * exactly the ordering the owner rejected.
             *
             * A null outcome means nothing was committed: already finished, or
             * a card with no staged outcome. Both are explained by `finish()`
             * itself, and neither may edit anything.
             */
            'done' => $this->afterFinish($operator, $chatId, $submission),
            default => null,
        };

        $this->telegram->answerCallbackQuery($callbackId);
    }

    private function captureNote(IntakeOperator $operator, string $chatId, IntakeConversation $conversation, string $text): void
    {
        $submission = IntakeSubmission::find((int) ($conversation->collected['submission_id'] ?? 0));
        $this->conversations->complete($chatId);

        if ($submission === null || ! $this->authorization->operatorCanManage($operator, $submission)) {
            $this->telegram->sendMessage($chatId, $this->messages->operatorNotFound());

            return;
        }
        // Re-asked at the write: claimed by somebody else since the prompt.
        if (! $this->authorization->operatorMayWork($operator, $submission)) {
            $this->telegram->sendMessage($chatId, $this->messages->claimTakenByAnother());

            return;
        }
        if (! IntakeSubmission::isOperatorWork((string) $submission->command)) {
            $this->telegram->sendMessage($chatId, $this->messages->operatorNotOperatorWork());

            return;
        }

        $this->statuses->change($operator->user, $submission, null, $text, true);
        $this->notifyCustomerNote($submission);
        $this->telegram->sendMessage($chatId, $this->messages->operatorNoteSaved($submission));
    }

    /*
     * Both requester notifications now live in `RequestStatusNotifier`, because
     * the Requests page completes work too and had never told anybody anything.
     * The wording, the relay mirroring and the reply anchor are unchanged — they
     * moved so that the two surfaces cannot send different messages.
     */
    private function notifyCustomerStatus(IntakeSubmission $submission): void
    {
        $this->requesterNotices->statusChanged($submission);
    }

    private function notifyCustomerNote(IntakeSubmission $submission): void
    {
        $this->requesterNotices->noteAdded($submission);
    }

    private function activeOperator(string $telegramId): ?IntakeOperator
    {
        if ($telegramId === '') {
            return null;
        }

        /*
         * The chat must be this person's CURRENT one, exactly as the
         * private-message path already requires. Relinking a user's Telegram
         * moved `users.telegram_chat_id` and left `intake_operators.telegram_id`
         * alone, so the OLD phone kept completing, converting and handing
         * requests to the supplier on every Classification the Operator holds.
         *
         * A user with no linked chat is NOT accepted. Doing so kept the old
         * phone working after an explicit unlink — the row keeps its chat, and
         * the Operator was outside `IntakeIdentityLinkGuard` — so the hole
         * stayed open by the other door. The guard now covers Operators: an
         * active row cannot be created, rebound or reactivated beside a user
         * whose chat differs, and relinking or unlinking the user moves the
         * row with it in the same transaction (2026-10-16), so the old phone
         * matches neither side.
         */
        return IntakeOperator::with('user')
            ->where('telegram_id', $telegramId)
            ->where('is_active', true)
            ->whereHas('user', fn ($q) => $q->whereNull('disabled_at')->where('telegram_chat_id', $telegramId))
            ->first();
    }

    /**
     * A press of «📌 حجز الطلب». First claimant wins (`RequestClaimService`);
     * the winner's card becomes their working card, the others' leave their
     * phones, and a losing or stale press turns its own card into a one-line
     * tombstone with nothing of the request on it.
     */
    private function handleClaim(IntakeOperator $operator, string $chatId, string $callbackId, int $submissionId, ?int $pressedMessageId): void
    {
        ['outcome' => $outcome, 'submission' => $submission] = $this->claims->claim($operator, $submissionId);

        switch ($outcome) {
            case RequestClaimService::CLAIMED:
            case RequestClaimService::ALREADY_YOURS:
                /** @var IntakeSubmission $submission */
                $this->telegram->answerCallbackQuery($callbackId, $this->messages->claimSucceeded());
                if ($pressedMessageId !== null) {
                    $this->telegram->editMessageText($chatId, $pressedMessageId, $this->messages->operatorCard($submission), $this->operatorKeyboard($submission, $operator));
                }

                return;
            case RequestClaimService::TAKEN:
                $this->telegram->answerCallbackQuery($callbackId, $this->messages->claimTakenByAnother());
                $this->offers->tombstone($chatId, $pressedMessageId, $this->messages->claimTakenByAnother());

                return;
            case RequestClaimService::NOT_CLAIMABLE:
                $this->telegram->answerCallbackQuery($callbackId, $this->messages->claimNoLongerAvailable());
                $this->offers->tombstone($chatId, $pressedMessageId, $this->messages->claimNoLongerAvailable());

                return;
            default:
                $this->audit->denied('starlink-intake', 'intake.submission.callback_denied', $operator->user, [
                    'submission_id' => $submissionId,
                    'operator_id' => $operator->id,
                    'reason' => 'claim_forbidden',
                ]);
                $this->telegram->answerCallbackQuery($callbackId, $this->messages->operatorForbidden());
        }
    }

    /**
     * The request's recorded owner may no longer act on it (no longer serves
     * its Classification, switched off, disabled): their pending requests there
     * stop being theirs, audited — data from before the release hooks, or
     * drift. Released before anything is drawn, so every card the caller sends
     * next offers the request to claim; the caller sends them, not the release.
     */
    private function releaseIneligibleOwner(IntakeSubmission $submission): void
    {
        $submission->loadMissing('ownerOperator.user');
        $owner = $submission->ownerOperator;
        if ($owner === null || $submission->classification_id === null
            || ($owner->is_active && $this->authorization->operatorCanManage($owner, $submission))) {
            return;
        }

        $this->releases->release($owner, [(int) $submission->classification_id], RequestOwnershipReleaseService::REASON_OWNER_INELIGIBLE, null, offer: false);
        $submission->refresh();
        $submission->unsetRelation('ownerOperator');
    }

    /**
     * Refuse a work button on a request that is not this Operator's — claimed
     * by somebody else, or nobody's until claimed. True when it refused.
     */
    private function refusedAsNotOwner(IntakeOperator $operator, IntakeSubmission $submission, string $callbackId): bool
    {
        if ($this->authorization->operatorMayWork($operator, $submission)
            || ! IntakeSubmission::isOperatorWork((string) $submission->command)) {
            return false;
        }

        $this->audit->denied('starlink-intake', 'intake.submission.callback_denied', $operator->user, [
            'submission_id' => $submission->id,
            'operator_id' => $operator->id,
            'reason' => $submission->owner_operator_id === null ? 'not_claimed' : 'claimed_by_another',
        ]);
        $this->telegram->answerCallbackQuery(
            $callbackId,
            $submission->owner_operator_id === null ? $this->messages->claimFirst() : $this->messages->claimTakenByAnother(),
        );

        return true;
    }

    /**
     * Unowned requests of the Classifications this Operator holds that they
     * could claim now: Operator work, pending, approved or needing no approval,
     * not with the supplier. Newest first, bounded like `/طلباتي`.
     *
     * @return Collection<int,IntakeSubmission>
     */
    private function claimableForOperator(IntakeOperator $operator): Collection
    {
        $operator->loadMissing('user');
        $held = $this->operatorScope->heldClassificationIdsFor($operator->user);
        if ($held === []) {
            return new Collection;
        }

        return IntakeSubmission::query()
            ->operatorWork()
            ->whereNull('owner_operator_id')
            ->whereIn('classification_id', $held)
            ->where('status', IntakeSubmission::STATUS_PENDING)
            ->whereIn('approval_status', [
                IntakeSubmission::APPROVAL_NOT_REQUIRED,
                IntakeSubmission::APPROVAL_APPROVED,
            ])
            ->whereNotExists(fn ($q) => $q->selectRaw('1')
                ->from('intake_supplier_handoffs')
                ->whereColumn('intake_supplier_handoffs.submission_id', 'intake_submissions.id')
                ->where('intake_supplier_handoffs.active_slot', 1))
            ->orderByDesc('id')
            ->limit(self::MAX_PENDING)
            ->get();
    }

    /** @return Collection<int,IntakeSubmission> */
    private function pendingForOperator(IntakeOperator $operator): Collection
    {
        return IntakeSubmission::query()
            ->operatorWork()
            ->where('status', IntakeSubmission::STATUS_PENDING)
            ->where('owner_operator_id', $operator->id)
            /*
             * Awaiting a Classification Supervisor is not the Operator's work.
             *
             * `/mine` used to select on `status` alone, so a request sitting at
             * `approval_status = pending` appeared in the queue with its action
             * buttons — approvable work an Operator could complete before
             * anybody approved it. That was already reachable for New
             * Activation and the owner has now gated three more types, so the
             * queue has to ask the same question the routing does.
             *
             * `approved` and `not_required` are the two states that mean "this
             * is yours"; `pending` and `rejected` are not, and naming them
             * positively means a status added later is excluded until somebody
             * decides it belongs.
             */
            ->whereIn('approval_status', [
                IntakeSubmission::APPROVAL_NOT_REQUIRED,
                IntakeSubmission::APPROVAL_APPROVED,
            ])
            ->orderByDesc('id')
            ->limit(self::MAX_PENDING)
            ->get();
    }

    /**
     * `st:{outcome}:{id}` or `st:{outcome}:{id}:{rev}`.
     *
     * The revision is the request type's `command_revision` when the button
     * was drawn. A button from before revisions existed carries none and is
     * read as 0 — every request that was never converted — so it keeps working
     * exactly until the request it belongs to is converted, and not after.
     *
     * @return array{0: ?string, 1: int, 2: int} status (null if malformed), submission id, revision
     */
    private function parseCallback(string $data): array
    {
        $parts = explode(':', $data);
        if (! in_array(count($parts), [3, 4], true) || $parts[0] !== 'st') {
            return [null, 0, 0];
        }
        $status = match ($parts[1]) {
            'done' => IntakeSubmission::STATUS_DONE,
            'notdone' => IntakeSubmission::STATUS_NOT_DONE,
            default => null,
        };
        $revision = count($parts) === 4 ? (int) $parts[3] : 0;

        return [$status, (int) $parts[2], $revision];
    }

    /**
     * Drawn for the Operator it is sent to: only the request's own Operator
     * is offered «إحالة للمورد».
     *
     * @return array<int,array<int,array<string,mixed>>>
     */
    private function operatorKeyboard(IntakeSubmission $submission, IntakeOperator $viewer): array
    {
        return $this->keyboards->for($submission, $viewer);
    }
}
