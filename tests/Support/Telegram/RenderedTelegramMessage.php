<?php

declare(strict_types=1);

namespace Tests\Support\Telegram;

/**
 * One thing the sender could actually see, however it got there.
 *
 * A prompt reaches a Telegram chat by three different API calls — `sendMessage`,
 * `sendMessageDetailed` and `editMessageText` — and which one carried it is a
 * transport detail. A test that asserts "the sender was asked for the device
 * type" is asking about this object, not about the method name; pinning the
 * method is what made 27 test files break the day the wizard started editing
 * one message instead of sending five.
 *
 * `threadId` is null for an edit because Telegram has no such parameter there —
 * an edited message stays in the topic it was posted to. Group forwards, which
 * are the assertions that genuinely care about a thread, are always sends.
 */
final readonly class RenderedTelegramMessage
{
    public const METHOD_SEND = 'send';

    public const METHOD_EDIT = 'edit';

    /** @param array<int,array<int,array<string,mixed>>>|null $keyboard */
    public function __construct(
        public string $method,
        public string $chatId,
        public string $text,
        public ?int $threadId = null,
        public ?array $keyboard = null,
        public ?int $messageId = null,
        public bool $mirrorToRelay = false,
        public bool $ok = true,
        /** the message this one visually replies to, when the send carried one */
        public ?int $replyToMessageId = null,
    ) {}

    public function isEdit(): bool
    {
        return $this->method === self::METHOD_EDIT;
    }

    /** Every `callback_data` on this message's keyboard, in row order. */
    public function callbackData(): array
    {
        $found = [];
        foreach ($this->keyboard ?? [] as $row) {
            foreach ($row as $button) {
                if (isset($button['callback_data'])) {
                    $found[] = (string) $button['callback_data'];
                }
            }
        }

        return $found;
    }
}
