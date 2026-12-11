<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\Telegram;

use App\Modules\StarlinkIntake\Models\IntakeConversation;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Support\Facades\Log;

/**
 * One evolving bot message per conversation.
 *
 * The wizard used to leave a message per question, so a sender finished with a
 * column of stale prompts and every one of their keyboards still tappable. This
 * renders each state onto the same message instead.
 *
 * ## The separation
 *
 * The state machine decides *what* state the conversation is in. This decides
 * *how* that state reaches Telegram. Handlers pass text and buttons; nothing
 * outside this class chooses between `sendMessage` and `editMessageText`, and
 * nothing outside it writes the message id.
 *
 * It deliberately does not decide whether a callback is stale. That is a
 * question about the conversation's revision, the conversation's step and the
 * actor's authority — three things this class has no opinion about. It answers
 * only the narrow part it can see: whether a tap came from the message the
 * wizard is currently drawn on.
 *
 * ## Presentation failure is never business failure
 *
 * The state machine is authoritative. A message that cannot be edited is a
 * drawing problem: this sends a new one and records it. If even that fails the
 * conversation keeps its step, so the sender's next message is still understood
 * — they see nothing rather than losing their answers. What is never done is
 * rolling a state back because Telegram would not redraw it.
 */
final readonly class TelegramWizardPresenter
{
    /**
     * How long a wizard screen is remembered as no longer the newest message.
     * Longer than any conversation lives; the marker names one message id, so
     * an old one can never match a later screen.
     */
    private const DISPLACED_TTL_SECONDS = 86400;

    public function __construct(
        private IntakeTelegramClient $telegram,
        private Cache $cache,
    ) {}

    /**
     * Draw this state, editing the active message when there is one.
     *
     * `$onMessageId` is for the last message of a flow: the conversation row is
     * deleted before the confirmation is sent — that deletion is what proves the
     * request was written — so by then there is nothing left to read the message
     * id from, and without it the flow would end with its Confirm button still
     * on screen under a fresh success message.
     *
     * @param  array<int,array<int,array<string,mixed>>>|null  $keyboard
     * @return bool whether the sender can now see this state
     */
    public function render(
        string $chatId,
        ?IntakeConversation $conversation,
        string $text,
        ?array $keyboard = null,
        ?int $onMessageId = null,
    ): bool {
        return $this->renderDetailed($chatId, $conversation, $text, $keyboard, $onMessageId)->visible;
    }

    /**
     * `render()`, reporting WHICH message ended up carrying the state.
     *
     * The distinction matters exactly once: the closing confirmation. The
     * submission stores that message id as the reply anchor for later status
     * updates, and an anchor pointing at a superseded message — the wizard
     * message the presenter abandoned when its edit failed — would thread
     * every update onto a message the sender may no longer have.
     *
     * @param  array<int,array<int,array<string,mixed>>>|null  $keyboard
     */
    public function renderDetailed(
        string $chatId,
        ?IntakeConversation $conversation,
        string $text,
        ?array $keyboard = null,
        ?int $onMessageId = null,
    ): WizardRenderResult {
        $messageId = $conversation?->telegram_wizard_message_id ?? $onMessageId;

        if ($messageId !== null && $this->takeDisplaced($chatId, (int) $messageId)) {
            return $this->moveBelow($chatId, $conversation, (int) $messageId, $text, $keyboard);
        }

        if ($messageId !== null) {
            $edited = $this->telegram->editMessageText($chatId, (int) $messageId, $text, $keyboard);
            if ($edited->ok) {
                return new WizardRenderResult(true, (int) $messageId);
            }

            if (! IntakeTelegramClient::describesUneditable($edited->errorDescription)) {
                /*
                 * An unexpected transport failure. Already logged by the client;
                 * falling through to a fresh message would post the prompt twice
                 * on a network blip, and the sender's screen still shows the
                 * previous state with its keyboard — which is a state they can
                 * act on. The business state is untouched either way, so the
                 * conversation recovers on their next message.
                 */
                return new WizardRenderResult(false, null);
            }

            // The message is gone or too old to edit. That is ordinary — a
            // sender can delete a bot message — so a new one takes its place.
            Log::info('intake.wizard.message_replaced', ['conversation_id' => $conversation?->id]);
        }

        return $this->sendFresh($chatId, $conversation, $text, $keyboard);
    }

    /**
     * Send a message that is not the wizard's: help, the device list, a
     * lookup's question or its answer.
     *
     * Always a new message. Drawn through `renderDetailed()` it would be edited
     * into the wizard's screen — the request's question replaced by help text,
     * its buttons gone — and a sender who stopped to check a device would come
     * back to a draft they could no longer see.
     *
     * The wizard's screen is left exactly as it was, buttons live, and
     * remembered as no longer the newest message: its next state is drawn
     * below rather than edited into a message up the chat, where nobody would
     * see the answer arrive and the draft would look stuck.
     *
     * @param  array<int,array<int,array<string,mixed>>>|null  $keyboard
     */
    public function sendAside(string $chatId, ?IntakeConversation $conversation, string $text, ?array $keyboard = null): WizardRenderResult
    {
        $result = $this->telegram->sendMessageDetailed($chatId, $text, null, $keyboard);
        if (! $result->ok) {
            return new WizardRenderResult(false, null);
        }

        $wizard = $conversation?->telegram_wizard_message_id;
        if ($wizard !== null) {
            $this->cache->put($this->displacedKey($chatId), (int) $wizard, self::DISPLACED_TTL_SECONDS);
        }

        return new WizardRenderResult(true, $result->messageId);
    }

    /**
     * Is this callback from the message the wizard is currently drawn on?
     *
     * A secondary check, and it is important to say why it is only that. The
     * same message id survives every state of a conversation on purpose, so two
     * taps from two different keyboards on the same screen are indistinguishable
     * here — this cannot tell a current button from one that was drawn three
     * states ago. The revision is what answers that.
     *
     * What this does catch is a tap on a *superseded* message: one the presenter
     * abandoned when an edit failed and it sent a replacement. Those keep their
     * old keyboard for as long as the sender scrolls back to them.
     *
     * A conversation with no message id yet — one open from before this existed
     * — is not judged here; its handler's own step check remains the guard,
     * which is what those conversations always had.
     */
    public function ownsMessage(?IntakeConversation $conversation, ?int $callbackMessageId): bool
    {
        $active = $conversation?->telegram_wizard_message_id;

        return $active === null
            || $callbackMessageId === null
            || (int) $active === $callbackMessageId;
    }

    /**
     * Draw this state as a new message below the ones sent aside, then take
     * the buttons off the old screen.
     *
     * In that order: if the new message does not arrive, the old screen keeps
     * buttons the sender can still use. Once it has, they would be refused
     * anyway — the conversation no longer owns that message — and taking them
     * off says so before anybody taps one.
     *
     * @param  array<int,array<int,array<string,mixed>>>|null  $keyboard
     */
    private function moveBelow(string $chatId, ?IntakeConversation $conversation, int $old, string $text, ?array $keyboard): WizardRenderResult
    {
        $moved = $this->sendFresh($chatId, $conversation, $text, $keyboard);
        if ($moved->visible) {
            $this->telegram->editMessageReplyMarkupDetailed($chatId, $old);
        }

        return $moved;
    }

    /** Was this screen sent aside from? Forgets the mark either way. */
    private function takeDisplaced(string $chatId, int $messageId): bool
    {
        $displaced = $this->cache->pull($this->displacedKey($chatId));

        return $displaced !== null && (int) $displaced === $messageId;
    }

    private function displacedKey(string $chatId): string
    {
        return 'starlink-intake.telegram.wizard-displaced.'.$chatId;
    }

    /** @param array<int,array<int,array<string,mixed>>>|null $keyboard */
    private function sendFresh(string $chatId, ?IntakeConversation $conversation, string $text, ?array $keyboard): WizardRenderResult
    {
        $result = $this->telegram->sendMessageDetailed($chatId, $text, null, $keyboard);

        if (! $result->ok) {
            return new WizardRenderResult(false, null);
        }

        if ($conversation === null) {
            return new WizardRenderResult(true, $result->messageId);
        }

        /*
         * Saved quietly and on its own.
         *
         * The row's business columns belong to the state machine, which may be
         * mid-transition around this call; writing only this one column keeps
         * the presenter from carrying somebody else's half-finished state to
         * the database.
         */
        $conversation->telegram_wizard_message_id = $result->messageId;
        $conversation->saveQuietly();

        return new WizardRenderResult(true, $result->messageId);
    }
}
