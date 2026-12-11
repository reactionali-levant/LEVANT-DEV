<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\SupplierTask;

use App\Modules\StarlinkIntake\Exceptions\SupplierTaskRefused;
use App\Modules\StarlinkIntake\Models\IntakeConversation;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Services\ActivationWorkflowService;
use App\Modules\StarlinkIntake\Services\ConversationService;
use App\Modules\StarlinkIntake\Services\EntityBound\DeviceIdentifierStep;
use App\Modules\StarlinkIntake\Services\SupplierHandoff\SupplierHandoffService;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeMessageCatalog;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeTelegramClient;
use Throwable;

/**
 * «طلبات المورد» in the Operator bot: `/مورد` → the device → what to ask
 * («💳 طلب دفع» or «💳 إضافة بطاقة للحساب») → an optional note → review →
 * «✅ إرسال إلى المورد».
 *
 *   (text)                    the device, then the note — the conversation's step says which
 *   os:p:{f}:{v} os:c:{f}:{v} the type
 *   os:s:{f}:{v}              no note
 *   os:y:{f}:{v}              confirmed — the task is created here, and only here
 *   os:x:{f}:{v}              cancelled
 *
 * `{v}` is the conversation's `state_version`, bumped every time a screen is
 * drawn, so a button from an earlier screen acts on nothing. `{f}` is this
 * flow's own random id, kept in the conversation: `/إلغاء` deletes the row and
 * the next `/مورد` starts its version at 0 again, so the version alone let a
 * cancelled flow's still-visible «✅» file the NEXT flow's account and type
 * from a message showing the old ones. The confirmation consumes the screen
 * once (`consume()`), so a double tap files one task and says so once. The device is resolved by `DeviceIdentifierStep`, the one
 * existing-account resolver every request type uses (number, serial, KIT, UT
 * or ACC; no second parser), and a device outside the Operator's
 * Classifications reads exactly like one that does not exist. Nothing is
 * written until confirmation, and then only by `SupplierTaskService::create()`
 * — the web's call — which re-authorises the Operator and the account under a
 * lock.
 *
 * ## One typed line, one question
 *
 * A conversation in the chat's one conversation row, so the device and the
 * note can never be read as another prompt's answer; and it refuses to OPEN
 * over any other question — another conversation, a supplier's open note or
 * an activation failure reason, which the bot reads BEFORE the Operator bot.
 * Each of those refuses to open while this one is open (`openIn()`).
 */
final readonly class SupplierTaskOperatorFlow
{
    public const COMMAND = 'operator_supplier_task';

    public const STEP_DEVICE = 'await_device';

    public const STEP_TYPE = 'await_type';

    public const STEP_NOTE = 'await_note';

    public const STEP_REVIEW = 'review';

    private const PREFIX = 'os';

    private const TYPES = ['p' => 'payment', 'c' => 'add_card'];

    public function __construct(
        private SupplierTaskService $tasks,
        private SupplierTaskCopy $copy,
        private DeviceIdentifierStep $identifiers,
        private ConversationService $conversations,
        private SupplierHandoffService $handoffs,
        private ActivationWorkflowService $activation,
        private IntakeMessageCatalog $messages,
        private IntakeTelegramClient $telegram,
    ) {}

    /**
     * Whether this chat is mid-way through «طلبات المورد». The private
     * questions read before the Operator bot ask it before they open, so the
     * device or the note typed here is never taken as their answer.
     */
    public static function openIn(string $chatId): bool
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

    /** `/مورد`: ask for the device, unless another question is open. */
    public function start(IntakeOperator $operator, string $chatId): void
    {
        $refusal = $this->openQuestionIn($chatId);
        if ($refusal === null && ! $this->tasks->supplierDestinationReady()) {
            $refusal = 'supplier_destination_missing';
        }
        if ($refusal !== null) {
            $this->telegram->sendMessage($chatId, $this->copy->flowRefused($refusal));

            return;
        }

        $this->conversations->startWith($chatId, self::COMMAND, self::STEP_DEVICE, ['flow' => bin2hex(random_bytes(4))]);
        $this->telegram->sendMessage($chatId, $this->copy->flowAskDevice());
    }

    /** A typed line while the flow is open: the device, or the note. */
    public function captureText(IntakeOperator $operator, string $chatId, IntakeConversation $conversation, string $text): void
    {
        match ($conversation->step) {
            self::STEP_DEVICE => $this->captureDevice($operator, $chatId, $conversation, $text),
            self::STEP_NOTE => $this->captureNote($chatId, $conversation, $text),
            default => $this->telegram->sendMessage($chatId, 'اضغط أحد الأزرار أعلاه، أو أرسل /إلغاء.'),
        };
    }

    /** «تخطي» typed at the note: the same as «⏭️ بدون ملاحظة». */
    public function skipsNote(?IntakeConversation $conversation): bool
    {
        return $conversation !== null && $conversation->command === self::COMMAND && $conversation->step === self::STEP_NOTE;
    }

    public function skipNote(string $chatId, IntakeConversation $conversation): void
    {
        $this->review($chatId, $conversation, null, null);
    }

    public function cancelledReply(): string
    {
        return $this->copy->flowCancelled();
    }

    public function handleCallback(IntakeOperator $operator, string $chatId, string $callbackId, string $data, ?int $messageId): void
    {
        $parsed = $this->parse($data);
        $conversation = $this->conversations->current($chatId);
        if ($parsed === null || $conversation === null || $conversation->command !== self::COMMAND
            || ! hash_equals((string) ($conversation->collected['flow'] ?? ''), $parsed[1])
            || (int) $conversation->state_version !== $parsed[2]) {
            $this->telegram->answerCallbackQuery($callbackId, $this->copy->flowStale());

            return;
        }
        [$action] = $parsed;

        match (true) {
            $action === 'x' => $this->cancel($chatId, $callbackId, $messageId),
            isset(self::TYPES[$action]) && $conversation->step === self::STEP_TYPE => $this->chooseType($chatId, $callbackId, $messageId, $conversation, self::TYPES[$action]),
            $action === 's' && $conversation->step === self::STEP_NOTE => $this->noNote($chatId, $callbackId, $messageId, $conversation),
            $action === 'y' && $conversation->step === self::STEP_REVIEW => $this->submit($operator, $chatId, $callbackId, $messageId, $conversation),
            default => $this->telegram->answerCallbackQuery($callbackId, $this->copy->flowStale()),
        };
    }

    private function captureDevice(IntakeOperator $operator, string $chatId, IntakeConversation $conversation, string $text): void
    {
        $result = $this->identifiers->attempt($conversation, $text);
        if ($result['failed'] !== null) {
            $this->telegram->sendMessage($chatId, $result['failed']->message);

            return;
        }
        $account = $result['account'];
        if ($account === null || $operator->user === null || ! $this->tasks->mayAskAbout($operator->user, $account)) {
            // Resolvable for this person as a requester, but not an account
            // they operate: the same sentence as no device at all.
            $this->telegram->sendMessage($chatId, $this->messages->deviceNotFoundInScope());

            return;
        }

        $conversation = $this->conversations->advance($conversation, [
            'account_id' => $account->id,
            'account_number' => (string) $account->account_number,
        ], self::STEP_TYPE);
        $version = $this->conversations->nextRevision($conversation);
        $this->telegram->sendMessage(
            $chatId,
            $this->identifiers->prompt($result['notice'], $this->copy->flowAskType((string) $account->account_number)),
            null,
            $this->copy->flowTypeKeyboard($this->flowOf($conversation), $version),
        );
    }

    private function chooseType(string $chatId, string $callbackId, ?int $messageId, IntakeConversation $conversation, string $type): void
    {
        $conversation = $this->conversations->advance($conversation, ['type' => $type], self::STEP_NOTE);
        $version = $this->conversations->nextRevision($conversation);
        $text = $this->copy->flowAskNote($type, (string) ($conversation->collected['account_number'] ?? ''));
        $messageId !== null
            ? $this->telegram->editMessageText($chatId, $messageId, $text, $this->copy->flowNoteKeyboard($this->flowOf($conversation), $version))
            : $this->telegram->sendMessage($chatId, $text, null, $this->copy->flowNoteKeyboard($this->flowOf($conversation), $version));
        $this->telegram->answerCallbackQuery($callbackId);
    }

    private function captureNote(string $chatId, IntakeConversation $conversation, string $text): void
    {
        $note = trim($text);
        if (mb_strlen($note) > SupplierTaskCopy::NOTE_MAX) {
            $this->telegram->sendMessage($chatId, $this->copy->flowNoteTooLong());

            return;
        }
        if (PaymentCardNumberGuard::contains($note)) {
            // Nothing of it is kept: not in the conversation, not anywhere.
            $this->telegram->sendMessage($chatId, $this->copy->flowNoteCarriesCard());

            return;
        }
        $this->review($chatId, $conversation, $note === '' ? null : $note, null);
    }

    private function noNote(string $chatId, string $callbackId, ?int $messageId, IntakeConversation $conversation): void
    {
        $this->review($chatId, $conversation, null, $messageId);
        $this->telegram->answerCallbackQuery($callbackId);
    }

    private function review(string $chatId, IntakeConversation $conversation, ?string $note, ?int $messageId): void
    {
        $conversation = $this->conversations->advance($conversation, ['note' => $note], self::STEP_REVIEW);
        $version = $this->conversations->nextRevision($conversation);
        $collected = $conversation->collected;
        $text = $this->copy->flowReview((string) ($collected['type'] ?? ''), (string) ($collected['account_number'] ?? ''), $note);
        $messageId !== null
            ? $this->telegram->editMessageText($chatId, $messageId, $text, $this->copy->flowReviewKeyboard($this->flowOf($conversation), $version))
            : $this->telegram->sendMessage($chatId, $text, null, $this->copy->flowReviewKeyboard($this->flowOf($conversation), $version));
    }

    private function submit(IntakeOperator $operator, string $chatId, string $callbackId, ?int $messageId, IntakeConversation $conversation): void
    {
        $collected = $conversation->collected;
        // Consumed before the write, and only once: of two taps racing on this
        // screen, the one whose delete removed nothing is told the screen is
        // gone — it used to go on, meet the one-open index and overwrite the
        // first tap's «أُرسل» with «يوجد طلب مماثل».
        if (! $this->consume($conversation)) {
            $this->telegram->answerCallbackQuery($callbackId, $this->copy->flowStale());

            return;
        }

        try {
            if ($operator->user === null) {
                throw new SupplierTaskRefused('permission_denied', 'no_user');
            }
            $task = $this->tasks->create(
                $operator->user,
                (int) ($collected['account_id'] ?? 0),
                (string) ($collected['type'] ?? ''),
                isset($collected['note']) ? (string) $collected['note'] : null,
                SupplierTaskService::CHANNEL_TELEGRAM,
            );
        } catch (SupplierTaskRefused $refused) {
            $text = $refused->codeName === 'account_not_matched'
                ? $this->messages->deviceNotFoundInScope()
                : $this->copy->flowRefused($refused->codeName);
            $messageId !== null ? $this->telegram->editMessageText($chatId, $messageId, $text) : $this->telegram->sendMessage($chatId, $text);
            $this->telegram->answerCallbackQuery($callbackId);

            return;
        } catch (Throwable $e) {
            // The screen is consumed either way; the Operator is told to look
            // before asking again rather than left on a spinner.
            report($e);
            $text = $this->copy->flowFailed();
            $messageId !== null ? $this->telegram->editMessageText($chatId, $messageId, $text) : $this->telegram->sendMessage($chatId, $text);
            $this->telegram->answerCallbackQuery($callbackId);

            return;
        }

        $sent = $this->copy->flowSent($task);
        $messageId !== null ? $this->telegram->editMessageText($chatId, $messageId, $sent) : $this->telegram->sendMessage($chatId, $sent);
        $this->telegram->answerCallbackQuery($callbackId, '📨');
    }

    private function cancel(string $chatId, string $callbackId, ?int $messageId): void
    {
        $this->conversations->cancel($chatId);
        if ($messageId !== null) {
            $this->telegram->editMessageText($chatId, $messageId, $this->copy->flowCancelled());
        }
        $this->telegram->answerCallbackQuery($callbackId);
    }

    /** The review screen, ended by exactly one tap: a conditional delete at this version. */
    private function consume(IntakeConversation $conversation): bool
    {
        return IntakeConversation::query()
            ->whereKey($conversation->id)
            ->where('step', self::STEP_REVIEW)
            ->where('state_version', $conversation->state_version)
            ->delete() === 1;
    }

    private function flowOf(IntakeConversation $conversation): string
    {
        return (string) ($conversation->collected['flow'] ?? '');
    }

    /** Another question this chat must answer first, or null. */
    private function openQuestionIn(string $chatId): ?string
    {
        $open = $this->conversations->current($chatId);

        return match (true) {
            $this->activation->readyPromptFor($chatId) !== null => 'activation_prompt_open',
            $this->handoffs->noteOpenIn($chatId) || SupplierTaskService::noteOpenIn($chatId) => 'supplier_note_open',
            $open !== null && $open->command !== self::COMMAND => 'prompt_open',
            default => null,
        };
    }

    /** @return array{0:string,1:string,2:int}|null */
    private function parse(string $data): ?array
    {
        $parts = explode(':', $data);
        if (count($parts) !== 4 || $parts[0] !== self::PREFIX || ! in_array($parts[1], ['p', 'c', 's', 'y', 'x'], true)
            || preg_match('/^[0-9a-f]{8}$/', $parts[2]) !== 1 || preg_match('/^\d{1,9}$/', $parts[3]) !== 1) {
            return null;
        }

        return [$parts[1], $parts[2], (int) $parts[3]];
    }
}
