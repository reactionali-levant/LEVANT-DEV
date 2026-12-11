<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\Telegram;

/**
 * What happened when we asked Telegram to create a forum topic.
 *
 * Three outcomes, and the third is the reason this type exists at all:
 *
 *  - **created** — the topic id came back.
 *  - **failure** — Telegram refused. It certainly did not create anything, so
 *    the attempt may be repeated later.
 *  - **uncertain** — the connection dropped. Telegram may have created the
 *    topic and we never saw the answer.
 *
 * `createForumTopic()` returned `?int`, which folded the last two together, and
 * the caller treated `null` as "it definitely failed". That is how a dropped
 * connection produced a second forum topic beside one that already existed —
 * the same customer with two conversations, which is the incident this
 * workstream exists to end.
 *
 * Telegram offers no idempotency key and no way to ask "did you create a topic
 * for me a moment ago", so an uncertain outcome cannot be resolved
 * automatically. The only honest answer is to stop and say so; `TelegramSendResult`
 * draws the same line for sends, and this is that line for topic creation.
 */
final readonly class ForumTopicResult
{
    private function __construct(
        public ?int $topicId,
        public bool $uncertain,
        public ?string $errorCode = null,
        public ?string $errorDescription = null,
    ) {}

    public static function created(int $topicId): self
    {
        return new self($topicId, false);
    }

    /** Telegram answered, and the answer was no. Safe to try again later. */
    public static function failure(string $errorCode, ?string $errorDescription = null): self
    {
        return new self(null, false, $errorCode, $errorDescription);
    }

    /** We never learned the outcome. Never retried automatically. */
    public static function uncertain(string $errorCode = 'transport_uncertain'): self
    {
        return new self(null, true, $errorCode);
    }

    public function isCreated(): bool
    {
        return $this->topicId !== null && $this->topicId > 0;
    }
}
