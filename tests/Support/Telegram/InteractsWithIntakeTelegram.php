<?php

declare(strict_types=1);

namespace Tests\Support\Telegram;

use App\Modules\StarlinkIntake\Models\IntakeConversation;
use App\Modules\StarlinkIntake\Services\Telegram\CustomerCallback;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeTelegramClient;

/**
 * Bind the recording Telegram client, and tap the buttons it drew.
 *
 * One line rather than the two every intake test used to repeat, and one place
 * to change if the binding ever needs more than an instance — which is the
 * reason the spy version had drifted into four slightly different shapes across
 * the suite.
 */
trait InteractsWithIntakeTelegram
{
    private ?FakeIntakeTelegramClient $intakeTelegramFake = null;

    protected function fakeIntakeTelegram(): FakeIntakeTelegramClient
    {
        $fake = new FakeIntakeTelegramClient;
        $this->app->instance(IntakeTelegramClient::class, $fake);

        return $this->intakeTelegramFake = $fake;
    }

    /**
     * The `callback_data` a real tap on this button would carry.
     *
     * Tests name a button the way a person does — `rv:send`, «إرسال» — and the
     * value that actually travels back carries the revision the screen was drawn
     * at. Resolving it here keeps that out of every flow test: they still say
     * "tap Send", and what they tap is whatever is genuinely on screen.
     *
     * Read from the newest keyboard the sender was actually shown, so a test
     * that taps a button cannot tap one the bot never drew. The conversation's
     * own revision is the fallback for the cases where there is no keyboard to
     * read — a forged tap, or a button from a screen that has been replaced —
     * and the buttons being stamped correctly in the first place is asserted
     * directly by the wizard-revision tests rather than assumed here.
     */
    /**
     * The `message_id` a real tap would arrive with.
     *
     * Telegram puts the message the button was drawn on into the callback, and
     * the wizard checks it: a tap from a message it has abandoned is refused.
     * Several tests used to fabricate a random number here, which was harmless
     * while nothing read it and is now the difference between simulating a tap
     * and simulating a tap on some other conversation's message.
     */
    protected function customerCallbackMessageId(string $chatId): int
    {
        $active = IntakeConversation::query()->where('telegram_id', $chatId)->value('telegram_wizard_message_id');

        return (int) ($active ?? $this->intakeTelegramFake?->lastRenderedMessageId($chatId) ?? 1);
    }

    protected function customerCallback(string $chatId, string $bare): string
    {
        if (! CustomerCallback::requiresRevision($bare)) {
            return $bare;
        }

        // Already a real value read off a keyboard. Some tests take the button
        // itself and tap it, which is the most faithful thing they can do.
        if (CustomerCallback::parse($bare)[1] !== null) {
            return $bare;
        }

        foreach (array_reverse($this->intakeTelegramFake?->renderHistoryFor($chatId) ?? []) as $message) {
            foreach ($message->callbackData() as $drawn) {
                if (CustomerCallback::parse($drawn)[0] === $bare) {
                    return $drawn;
                }
            }
        }

        $revision = IntakeConversation::query()->where('telegram_id', $chatId)->value('state_version');

        return $revision === null
            ? $bare
            : $bare.CustomerCallback::REVISION_SEPARATOR.base_convert((string) (int) $revision, 10, 36);
    }
}
