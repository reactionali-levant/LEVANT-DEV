<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\Lifecycle;

use App\Modules\StarlinkIntake\Models\IntakeCompletionDraft;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeTelegramClient;
use Illuminate\Support\Facades\Log;

/**
 * One evolving message for the completion card.
 *
 * The same rule the request wizard follows, applied to the operator's side: a
 * card that posted a new message per field would leave a column of stale
 * keyboards, every one of them still tappable, and the operator could not tell
 * which of them was current.
 *
 * ## Why this is not TelegramWizardPresenter
 *
 * That class draws a conversation's state and writes the message id onto
 * `intake_conversations`. This draws a draft's state and writes it onto
 * `intake_completion_drafts`. They share the decision — edit if there is a
 * message, send one and remember it if the edit is impossible — and differ in
 * the row they persist to. Generalising the wizard presenter to take an
 * arbitrary holder was the alternative, and it would have meant editing a class
 * the recovered feature depends on to serve a caller that did not exist yet.
 * The shared part is small and the sharing is stated here rather than
 * engineered.
 *
 * ## Presentation failure is not business failure
 *
 * If the card cannot be drawn, the draft is untouched and the operator's next
 * press still works. What must never happen is a completion refusing because
 * Telegram would not redraw a keyboard.
 */
final readonly class CompletionCardPresenter
{
    public function __construct(
        private IntakeTelegramClient $telegram,
        private CompletionCardCopy $copy,
    ) {}

    /**
     * Draw the card for this draft, editing the message it already owns.
     *
     * @param  string|null  $prompt  the free-text question, when one is open
     */
    public function render(
        string $chatId,
        IntakeSubmission $submission,
        IntakeCompletionDraft $draft,
        ?string $prompt = null,
    ): void {
        $text = $this->copy->card($submission, $draft, $prompt);
        $keyboard = $this->keyboard($submission, $draft, $prompt !== null);

        if ($draft->card_message_id !== null) {
            $edited = $this->telegram->editMessageText($chatId, (int) $draft->card_message_id, $text, $keyboard);
            if ($edited->ok) {
                return;
            }

            if (! IntakeTelegramClient::describesUneditable($edited->errorDescription)) {
                /*
                 * A transport failure rather than a gone message. Sending a
                 * fresh card here would post the same question twice on a
                 * network blip, and the operator's screen still shows the
                 * previous state with a keyboard they can act on.
                 */
                return;
            }

            Log::info('intake.completion_card.message_replaced', ['submission_id' => $submission->id]);
        }

        $sent = $this->telegram->sendMessageDetailed($chatId, $text, null, $keyboard);
        if (! $sent->ok) {
            return;
        }

        $draft->card_message_id = $sent->messageId;
        $draft->saveQuietly();
    }

    /**
     * The remaining choices.
     *
     * A captured field stops being offered — leaving its button drawn invites
     * an operator to re-answer a question the card is already showing as
     * answered, and the tick and the button would then disagree.
     *
     * While a prompt is open only إنهاء remains: the answer to that prompt is
     * the operator's next message, and a second field button there would race
     * the text they are about to type.
     *
     * @return array<int,array<int,array<string,mixed>>>
     */
    private function keyboard(IntakeSubmission $submission, IntakeCompletionDraft $draft, bool $awaitingText): array
    {
        $rows = [];

        if (! $awaitingText) {
            /*
             * The account fields are offered only where finishing would write
             * them — the same question the card body asks, through the same
             * method, so a button cannot appear beside a line that does not.
             */
            if ($draft->appliesAccountEffect()) {
                if (! $draft->hasFinancialStatus()) {
                    $rows[] = [['text' => $this->copy->financialButton(), 'callback_data' => "cf:fin:{$submission->id}"]];
                }
                if (! $draft->hasAccountNote()) {
                    $rows[] = [['text' => $this->copy->noteButton(), 'callback_data' => "cf:note:{$submission->id}"]];
                }
            }

            // Offered on every card and for both outcomes: there is always a
            // customer, and they are always owed the chance of a word.
            if (! $draft->hasCustomerNote()) {
                $rows[] = [['text' => $this->copy->customerNoteButton(), 'callback_data' => "cf:cust:{$submission->id}"]];
            }
        }

        $rows[] = [['text' => $this->copy->finishButton(), 'callback_data' => "cf:done:{$submission->id}"]];

        return $rows;
    }
}
