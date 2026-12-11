<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\SupplierHandoff;

use App\Modules\StarlinkIntake\Exceptions\SupplierHandoffRefused;
use App\Modules\StarlinkIntake\Models\IntakeConversation;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Models\IntakeSupplierHandoff as Handoff;
use App\Modules\StarlinkIntake\Services\ActivationWorkflowService;
use App\Modules\StarlinkIntake\Services\ConversationService;
use App\Modules\StarlinkIntake\Services\IntakeAuthorizationService;
use App\Modules\StarlinkIntake\Services\SupplierTask\SupplierTaskService;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeMessageCatalog;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeTelegramClient;
use App\Modules\StarlinkIntake\Services\Telegram\OperatorCardKeyboard;
use App\Platform\Audit\AuditLogger;

/**
 * «إحالة للمورد» on the Operator's card — the Telegram half of the handoff
 * the web already offers, and nothing more.
 *
 *   oh:m:{id}:{rev}           swap the card's buttons for the two reasons
 *   oh:p:{id}:{rev}           «💳 عليه دفع» — the handoff happens here
 *   oh:o:{id}:{rev}           «📝 سبب آخر» — ask for the words
 *   oh:x:{id}:{rev}           back to the card as the request now is
 *   oh:w:{id}:{rev}:{hid}     «إلغاء الإحالة للمورد» — ask once more
 *   oh:wy:{id}:{rev}:{hid}    confirmed — the withdrawal happens here
 *   (text reply)              the «سبب آخر» words — the handoff happens here
 *
 * Nothing is written except by `SupplierHandoffService::create()` and
 * `withdraw()`, the same calls the web makes, which re-check the Operator,
 * their scope, the request's ownership, its revision and its state under the
 * request's row lock. The menus are read-only previews of those same checks
 * (`refusalFor()`, `withdrawalRefusalFor()`), so an Operator is not asked for
 * a reason the service would refuse, and a button being on somebody's screen
 * is never evidence they may press it. The web keeps its fresh two-factor;
 * here the Telegram binding that authenticates every Operator action is the
 * authority, and the audit row says `channel: telegram`.
 *
 * ## One typed line, one question
 *
 * The «سبب آخر» words are a conversation (`COMMAND`, `STEP_REASON`) in the one
 * conversation row a chat has, so they can never be read as a completion
 * note, a conversion reason or an ordinary note — each of those is a
 * different command on the same row. The prompt refuses to OPEN over any
 * other question: a different conversation, a supplier's «❌» note, or an
 * activation failure reason. The last two are dispatched before the Operator
 * bot, so a reason typed beside them would have been taken as the supplier's
 * verdict on another request, or as why an activation failed — and for the
 * same reason each of them refuses to open while this one is open
 * (`reasonOpenIn()`).
 */
final readonly class OperatorSupplierHandoffFlow
{
    public const COMMAND = 'operator_supplier_handoff';

    public const STEP_REASON = 'await_handoff_reason';

    public const MENU = 'm';

    public const PAYMENT_DUE = 'p';

    public const OTHER = 'o';

    public const BACK = 'x';

    public const WITHDRAW = 'w';

    public const WITHDRAW_CONFIRMED = 'wy';

    private const PREFIX = 'oh';

    private const ACTIONS = [self::MENU, self::PAYMENT_DUE, self::OTHER, self::BACK, self::WITHDRAW, self::WITHDRAW_CONFIRMED];

    /** Refusals after which the card on screen no longer describes the request. */
    private const REDRAW_ON = ['stale', 'not_pending', 'not_handoffable', 'activation_active', 'already_with_supplier', 'awaiting_approval', 'handoff_not_active'];

    public function __construct(
        private SupplierHandoffService $handoffs,
        private SupplierHandoffCopy $copy,
        private ConversationService $conversationState,
        private ActivationWorkflowService $activation,
        private IntakeTelegramClient $telegram,
        private IntakeMessageCatalog $messages,
        private OperatorCardKeyboard $keyboards,
        private IntakeAuthorizationService $authorization,
        private AuditLogger $audit,
    ) {}

    /** The one spelling of every button this flow answers. */
    public static function callback(string $action, IntakeSubmission $submission, ?int $handoffId = null): string
    {
        $data = self::PREFIX.':'.$action.':'.$submission->id.':'.(int) $submission->command_revision;

        return $handoffId === null ? $data : $data.':'.$handoffId;
    }

    /**
     * Whether this chat has a «سبب آخر» question open. The two private
     * questions the bot reads BEFORE this one — an activation failure reason
     * and a supplier's «❌» note — ask it before they open, so a reason already
     * asked for is never filed as their answer (the mirror of
     * `openQuestionIn()`). An expired question holds nothing back.
     */
    public static function reasonOpenIn(string $chatId): bool
    {
        return IntakeConversation::query()
            ->where('telegram_id', $chatId)
            ->where('command', self::COMMAND)
            ->where('expires_at', '>', now())
            ->exists();
    }

    public function handles(string $data): bool
    {
        return str_starts_with($data, self::PREFIX.':');
    }

    public function handleCallback(IntakeOperator $operator, string $chatId, string $callbackId, string $data, ?int $messageId): void
    {
        $parsed = $this->parse($data);
        if ($parsed === null) {
            $this->telegram->answerCallbackQuery($callbackId);

            return;
        }
        [$action, $submissionId, $revision, $handoffId] = $parsed;
        $submission = IntakeSubmission::find($submissionId);

        // Authority first, for EVERY action including «رجوع»: the id in a
        // callback is whatever the sender chose, and redrawing a card renders
        // that request into the caller's chat.
        if ($submission === null || ! $this->authorization->operatorCanManage($operator, $submission)) {
            $this->audit->denied('starlink-intake', 'intake.submission.callback_denied', $operator->user, [
                'submission_id' => $submissionId,
                'operator_id' => $operator->id,
                'reason' => 'supplier_handoff_out_of_scope',
            ]);
            $this->telegram->answerCallbackQuery($callbackId, $this->messages->operatorForbidden());

            return;
        }

        match ($action) {
            self::BACK => $this->back($operator, $chatId, $callbackId, $messageId, $submission),
            self::MENU => $this->menu($operator, $chatId, $callbackId, $messageId, $submission, $revision),
            self::PAYMENT_DUE => $this->handOffForPayment($operator, $chatId, $callbackId, $messageId, $submission, $revision),
            self::OTHER => $this->askReason($operator, $chatId, $callbackId, $messageId, $submission, $revision),
            self::WITHDRAW => $this->confirmWithdrawal($operator, $chatId, $callbackId, $messageId, $submission, $revision, (int) $handoffId),
            self::WITHDRAW_CONFIRMED => $this->withdraw($operator, $chatId, $callbackId, $messageId, $submission, $revision, (int) $handoffId),
        };
    }

    /**
     * The «سبب آخر» words arrived: hand the request off with them, or say why
     * not. Only a reason of the wrong length keeps the question open — every
     * other refusal means the request moved on, and ends it.
     */
    public function captureReason(IntakeOperator $operator, string $chatId, IntakeConversation $conversation, string $text): void
    {
        $collected = $conversation->collected;
        try {
            $handoff = $this->handoffs->create(
                $operator->user,
                $operator,
                (int) ($collected['submission_id'] ?? 0),
                Handoff::REASON_OTHER,
                $text,
                (int) ($collected['revision'] ?? -1),
                SupplierHandoffService::CHANNEL_TELEGRAM,
            );
        } catch (SupplierHandoffRefused $refused) {
            // Only words that can be typed again keep the question open.
            if (! in_array($refused->reason, ['invalid_reason', 'card_number'], true)) {
                $this->conversationState->complete($chatId);
            }
            $this->telegram->sendMessage($chatId, $this->copy->operatorRefused($refused->reason));

            return;
        }

        $this->conversationState->complete($chatId);
        $submission = IntakeSubmission::query()->findOrFail($handoff->submission_id);
        $origin = $collected['origin_message_id'] ?? null;
        $this->redraw($operator, $chatId, is_int($origin) ? $origin : null, $submission);
        $this->telegram->sendMessage($chatId, $this->copy->operatorHandedOffWithReason($handoff, $submission));
    }

    /** The words the flow says when its own question is cancelled. */
    public function cancelledReply(): string
    {
        return $this->copy->operatorReasonCancelled();
    }

    private function back(IntakeOperator $operator, string $chatId, string $callbackId, ?int $messageId, IntakeSubmission $submission): void
    {
        // Harmless whatever the state: the keyboard drawn is the one the
        // request's CURRENT state allows this Operator.
        $this->redraw($operator, $chatId, $messageId, $submission);
        $this->telegram->answerCallbackQuery($callbackId);
    }

    private function menu(IntakeOperator $operator, string $chatId, string $callbackId, ?int $messageId, IntakeSubmission $submission, int $revision): void
    {
        if ($this->refused($this->handoffs->refusalFor($operator, $submission, $revision), $operator, $chatId, $callbackId, $messageId, $submission)) {
            return;
        }
        if ($messageId !== null) {
            $this->telegram->editMessageText($chatId, $messageId, $this->messages->operatorCard($submission), $this->keyboards->handoffReasons($submission));
        }
        $this->telegram->answerCallbackQuery($callbackId);
    }

    private function handOffForPayment(IntakeOperator $operator, string $chatId, string $callbackId, ?int $messageId, IntakeSubmission $submission, int $revision): void
    {
        try {
            $this->handoffs->create($operator->user, $operator, $submission->id, Handoff::REASON_PAYMENT_DUE, null, $revision, SupplierHandoffService::CHANNEL_TELEGRAM);
        } catch (SupplierHandoffRefused $refused) {
            $this->refused($refused->reason, $operator, $chatId, $callbackId, $messageId, $submission);

            return;
        }

        // A «سبب آخر» question left open for this request asks about a
        // handoff that now exists.
        $open = $this->conversationState->current($chatId);
        if ($open !== null && $open->command === self::COMMAND && (int) ($open->collected['submission_id'] ?? 0) === $submission->id) {
            $this->conversationState->complete($chatId);
        }

        $this->telegram->answerCallbackQuery($callbackId, $this->copy->operatorHandedOff());
        $this->redraw($operator, $chatId, $messageId, $submission);
    }

    private function askReason(IntakeOperator $operator, string $chatId, string $callbackId, ?int $messageId, IntakeSubmission $submission, int $revision): void
    {
        $refusal = $this->handoffs->refusalFor($operator, $submission, $revision) ?? $this->openQuestionIn($chatId);
        if ($this->refused($refusal, $operator, $chatId, $callbackId, $messageId, $submission)) {
            return;
        }

        $this->conversationState->startWith($chatId, self::COMMAND, self::STEP_REASON, [
            'submission_id' => $submission->id,
            'revision' => $revision,
            'origin_message_id' => $messageId,
        ]);
        $this->telegram->sendMessage($chatId, $this->copy->operatorReasonPrompt($submission));
        $this->telegram->answerCallbackQuery($callbackId);
    }

    private function confirmWithdrawal(IntakeOperator $operator, string $chatId, string $callbackId, ?int $messageId, IntakeSubmission $submission, int $revision, int $handoffId): void
    {
        if ($this->refused($this->handoffs->withdrawalRefusalFor($operator, $submission, $handoffId, $revision), $operator, $chatId, $callbackId, $messageId, $submission)) {
            return;
        }
        if ($messageId !== null) {
            $this->telegram->editMessageText($chatId, $messageId, $this->messages->operatorCard($submission), $this->keyboards->withdrawConfirmation($submission, $handoffId));
        }
        $this->telegram->answerCallbackQuery($callbackId, $this->copy->operatorConfirmWithdrawal());
    }

    private function withdraw(IntakeOperator $operator, string $chatId, string $callbackId, ?int $messageId, IntakeSubmission $submission, int $revision, int $handoffId): void
    {
        try {
            $this->handoffs->withdraw($operator->user, $operator, $submission->id, $handoffId, $revision, SupplierHandoffService::CHANNEL_TELEGRAM);
        } catch (SupplierHandoffRefused $refused) {
            $this->refused($refused->reason, $operator, $chatId, $callbackId, $messageId, $submission);

            return;
        }

        $this->telegram->answerCallbackQuery($callbackId, $this->copy->operatorWithdrawn());
        $this->redraw($operator, $chatId, $messageId, $submission);
    }

    /**
     * Another question this chat must answer first, or null.
     *
     * One conversation row per chat, so opening this one over another would
     * silently discard it; and a supplier's note or an activation reason is
     * read BEFORE the Operator bot, so a reason typed beside one would be
     * taken as the other's answer.
     */
    private function openQuestionIn(string $chatId): ?string
    {
        $open = $this->conversationState->current($chatId);

        return match (true) {
            $this->activation->readyPromptFor($chatId) !== null => 'activation_prompt_open',
            $this->handoffs->noteOpenIn($chatId) || SupplierTaskService::noteOpenIn($chatId) => 'supplier_note_open',
            $open !== null && $open->command !== self::COMMAND => 'prompt_open',
            default => null,
        };
    }

    /** Answers a refusal, and redraws a card that no longer describes the request. */
    private function refused(?string $reason, IntakeOperator $operator, string $chatId, string $callbackId, ?int $messageId, IntakeSubmission $submission): bool
    {
        if ($reason === null) {
            return false;
        }
        $this->telegram->answerCallbackQuery($callbackId, $this->copy->operatorRefused($reason));
        if (in_array($reason, self::REDRAW_ON, true)) {
            $this->redraw($operator, $chatId, $messageId, $submission);
        }

        return true;
    }

    private function redraw(IntakeOperator $operator, string $chatId, ?int $messageId, IntakeSubmission $submission): void
    {
        if ($messageId === null) {
            return;
        }
        $fresh = $submission->fresh() ?? $submission;
        $this->telegram->editMessageText($chatId, $messageId, $this->messages->operatorCard($fresh), $this->keyboards->for($fresh, $operator));
    }

    /**
     * `oh:{action}:{id}:{rev}`, and `:{hid}` for the two withdrawal buttons
     * only. Anything else is not one of this flow's buttons.
     *
     * @return array{0:string,1:int,2:int,3:?int}|null
     */
    private function parse(string $data): ?array
    {
        $parts = explode(':', $data);
        $withdrawal = in_array($parts[1] ?? '', [self::WITHDRAW, self::WITHDRAW_CONFIRMED], true);
        if ($parts[0] !== self::PREFIX || ! in_array($parts[1] ?? '', self::ACTIONS, true)
            || count($parts) !== ($withdrawal ? 5 : 4)) {
            return null;
        }
        foreach (array_slice($parts, 2) as $number) {
            if (preg_match('/^\d{1,18}$/', $number) !== 1) {
                return null;
            }
        }

        return [$parts[1], (int) $parts[2], (int) $parts[3], $withdrawal ? (int) $parts[4] : null];
    }
}
