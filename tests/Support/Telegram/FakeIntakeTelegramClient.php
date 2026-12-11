<?php

declare(strict_types=1);

namespace Tests\Support\Telegram;

use App\Modules\StarlinkIntake\Services\Telegram\ForumTopicResult;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeTelegramClient;
use App\Modules\StarlinkIntake\Services\Telegram\TelegramSendResult;
use PHPUnit\Framework\Assert;

/**
 * The intake bot's Telegram surface, recorded instead of sent.
 *
 * ## Why not a Mockery spy
 *
 * A spy records *method calls*, so every assertion written against one names a
 * method: `shouldHaveReceived('sendMessage')`. That was fine while one prompt
 * meant one `sendMessage`. The single-message wizard makes the same visible
 * prompt arrive as `sendMessageDetailed` the first time and `editMessageText`
 * every time after, so a method-named assertion now answers a question nobody
 * was asking — and answers it wrongly, because the sender did see the prompt.
 *
 * This records what the sender saw. `assertRendered()` matches across sends and
 * edits alike, which is why the migration off the spies could be done while
 * production behaviour was still unchanged: the same closures, the same
 * arguments, the same verdicts.
 *
 * A spy also returns null from everything, so `sendMessageDetailed()->ok` was a
 * TypeError waiting for whichever test first walked that path. This returns real
 * `TelegramSendResult`s with deterministic message ids, which is what makes the
 * wizard's edit-in-place behaviour testable at all.
 *
 * ## Failure injection
 *
 * Telegram fails in kinds, not in codes: an edit can be refused because the
 * message is gone (send a new one), because nothing changed (already correct),
 * or because the transport blinked (do not spam the chat). The presenter branches
 * on all three and each has its own setter here.
 */
final class FakeIntakeTelegramClient extends IntakeTelegramClient
{
    /** @var list<RenderedTelegramMessage> */
    private array $rendered = [];

    /** @var list<array{callbackQueryId:string,text:string}> */
    private array $acknowledgements = [];

    /** @var list<array{method:string,arguments:array<int,mixed>}> */
    private array $otherCalls = [];

    /**
     * Deterministic and distinguishable.
     *
     * Starts high enough that a real assertion about a message id cannot pass by
     * coincidence against a small fixture number (a submission id, a topic id).
     */
    private int $nextMessageId = 9001;

    private ?TelegramSendResult $sendFailure = null;

    /** @var (callable(string,string):bool)|null */
    private $sendFailurePredicate = null;

    /** @var (callable(string,string):bool)|null */
    private $sendThrowPredicate = null;

    private ?\Throwable $sendThrowable = null;

    private ?TelegramSendResult $editFailure = null;

    private ?TelegramSendResult $copyFailure = null;

    private ?TelegramSendResult $deleteFailure = null;

    /** @var list<array{0:string,1:int}> */
    private array $deleted = [];

    private ?ForumTopicResult $topicCreationFailure = null;

    /** @var array<string,int> */
    private array $forumTopics = [];

    private ?int $defaultForumTopicId = null;

    public function __construct()
    {
        // Deliberately does not call the parent constructor. Every method that
        // would touch the HTTP factory or the config is overridden below, so the
        // fake needs neither — and taking them would make every test that binds
        // this thing build a config array it never uses.
    }

    // -----------------------------------------------------------------------
    // The recorded surface
    // -----------------------------------------------------------------------

    public function sendMessage(int|string $chatId, string $text, ?int $threadId = null, ?array $inlineKeyboard = null, bool $mirrorToRelay = false, ?int $replyToMessageId = null): bool
    {
        return $this->sendMessageDetailed($chatId, $text, $threadId, $inlineKeyboard, $mirrorToRelay, $replyToMessageId)->ok;
    }

    public function sendMessageDetailed(int|string $chatId, string $text, ?int $threadId = null, ?array $inlineKeyboard = null, bool $mirrorToRelay = false, ?int $replyToMessageId = null): TelegramSendResult
    {
        // The real client's own precondition, reproduced because callers branch
        // on it: a thread id below 1 is refused before any request is made.
        if ($threadId !== null && $threadId < 1) {
            return TelegramSendResult::failure('invalid_thread_id');
        }

        if ($this->sendThrowPredicate !== null && ($this->sendThrowPredicate)((string) $chatId, $text)) {
            throw $this->sendThrowable ?? new \RuntimeException('telegram exploded');
        }

        if ($this->sendFailure === null && $this->sendFailurePredicate !== null && ($this->sendFailurePredicate)((string) $chatId, $text)) {
            $this->rendered[] = new RenderedTelegramMessage(
                RenderedTelegramMessage::METHOD_SEND,
                (string) $chatId,
                $text,
                $threadId,
                $inlineKeyboard,
                null,
                $mirrorToRelay,
                false,
            );

            return TelegramSendResult::failure('403', 'Forbidden: bot was blocked by the user');
        }

        if ($this->sendFailure !== null) {
            $this->rendered[] = new RenderedTelegramMessage(
                RenderedTelegramMessage::METHOD_SEND,
                (string) $chatId,
                $text,
                $threadId,
                $inlineKeyboard,
                null,
                $mirrorToRelay,
                false,
            );

            return $this->sendFailure;
        }

        $messageId = $this->nextMessageId++;
        $this->rendered[] = new RenderedTelegramMessage(
            RenderedTelegramMessage::METHOD_SEND,
            (string) $chatId,
            $text,
            $threadId,
            $inlineKeyboard,
            $messageId,
            $mirrorToRelay,
            replyToMessageId: $replyToMessageId,
        );

        return TelegramSendResult::success($messageId);
    }

    public function editMessageText(int|string $chatId, int $messageId, string $text, ?array $inlineKeyboard = null): TelegramSendResult
    {
        if ($this->editFailure !== null) {
            /*
             * "message is not modified" is success in the real client, and the
             * fake must agree — a test that injects it is asking what the
             * presenter does when Telegram says the screen is already right,
             * and the answer is "nothing, successfully". Reproduced rather than
             * shared because the real mapping lives behind a private method;
             * `IntakeTelegramClientTest` pins the real one.
             */
            if (str_contains(mb_strtolower((string) $this->editFailure->errorDescription), 'message is not modified')) {
                $this->rendered[] = new RenderedTelegramMessage(
                    RenderedTelegramMessage::METHOD_EDIT,
                    (string) $chatId,
                    $text,
                    null,
                    $inlineKeyboard,
                    $messageId,
                );

                return TelegramSendResult::success($messageId);
            }

            $this->rendered[] = new RenderedTelegramMessage(
                RenderedTelegramMessage::METHOD_EDIT,
                (string) $chatId,
                $text,
                null,
                $inlineKeyboard,
                $messageId,
                false,
                false,
            );

            return $this->editFailure;
        }

        $this->rendered[] = new RenderedTelegramMessage(
            RenderedTelegramMessage::METHOD_EDIT,
            (string) $chatId,
            $text,
            null,
            $inlineKeyboard,
            $messageId,
        );

        return TelegramSendResult::success($messageId);
    }

    public function answerCallbackQuery(string $callbackQueryId, string $text = ''): bool
    {
        $this->acknowledgements[] = ['callbackQueryId' => $callbackQueryId, 'text' => $text];

        return true;
    }

    public function setMyCommands(array $commands, ?array $scope = null): bool
    {
        $this->otherCalls[] = ['method' => 'setMyCommands', 'arguments' => [$commands, $scope]];

        return true;
    }

    public function createForumTopic(int|string $chatId, string $name): ?int
    {
        return $this->createForumTopicDetailed($chatId, $name)->topicId;
    }

    /**
     * The relay creates through this one, because it must distinguish a refusal
     * (retry later) from a dropped connection (never retry — Telegram may have
     * created the topic and we never saw the id).
     *
     * `failTopicCreationAsUncertain()` injects the second case.
     */
    public function createForumTopicDetailed(int|string $chatId, string $name): ForumTopicResult
    {
        $this->otherCalls[] = ['method' => 'createForumTopicDetailed', 'arguments' => [(string) $chatId, $name]];

        if ($this->topicCreationFailure !== null) {
            return $this->topicCreationFailure;
        }

        $topicId = $this->forumTopics[$name] ?? $this->defaultForumTopicId;

        return $topicId === null
            ? ForumTopicResult::failure('400', 'Bad Request: chat not found')
            : ForumTopicResult::created($topicId);
    }

    /** The connection dropped: the relay must not create another topic later. */
    public function failTopicCreationAsUncertain(): self
    {
        $this->topicCreationFailure = ForumTopicResult::uncertain();

        return $this;
    }

    /** Telegram refused outright: a later attempt is safe. */
    public function failTopicCreationDefinitely(string $description = 'Bad Request: chat not found'): self
    {
        $this->topicCreationFailure = ForumTopicResult::failure('400', $description);

        return $this;
    }

    public function editMessageReplyMarkupDetailed(int|string $chatId, int $messageId): TelegramSendResult
    {
        $this->otherCalls[] = ['method' => 'editMessageReplyMarkupDetailed', 'arguments' => [(string) $chatId, $messageId]];

        return TelegramSendResult::success($messageId);
    }

    public function deleteMessageDetailed(int|string $chatId, int $messageId): TelegramSendResult
    {
        $this->otherCalls[] = ['method' => 'deleteMessage', 'arguments' => [(string) $chatId, $messageId]];
        if ($this->deleteFailure !== null) {
            return $this->deleteFailure;
        }
        $this->deleted[] = [(string) $chatId, $messageId];

        return TelegramSendResult::success($messageId);
    }

    /** Telegram refuses deletions from now on (too old, no rights). */
    public function failDeletes(string $description = 'Bad Request: message can\'t be deleted'): self
    {
        $this->deleteFailure = TelegramSendResult::failure('400', $description);

        return $this;
    }

    /** @return list<array{0:string,1:int}> chat, message id — every message the bot deleted */
    public function deletedMessages(): array
    {
        return $this->deleted;
    }

    public function copyMessage(int|string $chatId, int|string $fromChatId, int $messageId, ?int $threadId = null): bool
    {
        return $this->copyMessageDetailed($chatId, $fromChatId, $messageId, $threadId)->ok;
    }

    /**
     * The relay copies through this one, because it needs to know WHY a copy
     * failed: only "the topic is gone" justifies creating a replacement.
     *
     * `failCopiesAsThreadGone()` below injects that case; everything else
     * succeeds, so a test that does not care keeps the simple behaviour.
     */
    public function copyMessageDetailed(int|string $chatId, int|string $fromChatId, int $messageId, ?int $threadId = null): TelegramSendResult
    {
        $this->otherCalls[] = ['method' => 'copyMessageDetailed', 'arguments' => [(string) $chatId, (string) $fromChatId, $messageId, $threadId]];

        return $this->copyFailure ?? TelegramSendResult::success();
    }

    // -----------------------------------------------------------------------
    // Failure injection
    // -----------------------------------------------------------------------

    /** The forum topic no longer exists: the relay should replace it, in the same group. */
    public function failCopiesAsThreadGone(string $description = 'Bad Request: message thread not found'): self
    {
        $this->copyFailure = TelegramSendResult::failure('400', $description);

        return $this;
    }

    /** A dropped connection: the relay must NOT treat this as a deleted topic. */
    public function failCopiesAsUncertain(): self
    {
        $this->copyFailure = TelegramSendResult::uncertain();

        return $this;
    }

    /** The message is gone or too old: the presenter should send a replacement. */
    public function failEditsAsUneditable(string $description = 'Bad Request: message to edit not found'): self
    {
        $this->editFailure = TelegramSendResult::failure('400', $description);

        return $this;
    }

    /** Nothing changed. Telegram calls it an error; the client calls it success. */
    public function failEditsAsUnmodified(): self
    {
        $this->editFailure = TelegramSendResult::failure('400', 'Bad Request: message is not modified');

        return $this;
    }

    /** The transport blinked. Not a reason to post the prompt a second time. */
    public function failEditsUnexpectedly(string $description = 'Bad Gateway'): self
    {
        $this->editFailure = TelegramSendResult::failure('502', $description);

        return $this;
    }

    public function failSends(string $errorCode = '403', string $description = 'Forbidden: bot was blocked by the user'): self
    {
        $this->sendFailure = TelegramSendResult::failure($errorCode, $description);

        return $this;
    }

    /**
     * Every send ends with the transport unsure whether Telegram delivered it
     * — a timeout after the request went out. Not a refusal: the message may
     * be on the phone, and a caller that re-sends it is spamming.
     */
    public function failSendsAsUncertain(): self
    {
        $this->sendFailure = TelegramSendResult::uncertain();

        return $this;
    }

    /**
     * Fail only the sends this predicate picks out.
     *
     * For the tests that ask what happens when one recipient is unreachable and
     * the rest are fine — a blocked admin, a chat that refuses the confirmation
     * — which is a different question from "Telegram is down".
     *
     * @param  callable(string,string):bool  $predicate  (chatId, text)
     */
    public function failSendsWhen(callable $predicate): self
    {
        $this->sendFailurePredicate = $predicate;

        return $this;
    }

    /**
     * Blow up on the sends this predicate picks out.
     *
     * Different from `failSendsWhen()` on purpose: a refused send is Telegram
     * saying no, and a thrown one is the transport failing in a way the caller
     * did not plan for. The tests that care are asking whether a notification
     * exploding can take a committed request down with it.
     *
     * @param  callable(string,string):bool  $predicate  (chatId, text)
     */
    public function throwOnSendWhen(callable $predicate, ?\Throwable $exception = null): self
    {
        $this->sendThrowPredicate = $predicate;
        $this->sendThrowable = $exception;

        return $this;
    }

    public function stopFailing(): self
    {
        $this->sendFailure = null;
        $this->editFailure = null;
        $this->sendFailurePredicate = null;
        $this->sendThrowPredicate = null;

        return $this;
    }

    /** @param string|null $name null means "whatever the caller asks for". */
    public function willCreateForumTopic(int $topicId, ?string $name = null): self
    {
        if ($name === null) {
            $this->defaultForumTopicId = $topicId;
        } else {
            $this->forumTopics[$name] = $topicId;
        }

        return $this;
    }

    // -----------------------------------------------------------------------
    // What the sender saw
    // -----------------------------------------------------------------------

    /** @return list<RenderedTelegramMessage> */
    public function renderHistory(): array
    {
        return $this->rendered;
    }

    /** @return list<RenderedTelegramMessage> */
    public function renderHistoryFor(int|string $chatId): array
    {
        return array_values(array_filter(
            $this->rendered,
            fn (RenderedTelegramMessage $m): bool => $m->chatId === (string) $chatId,
        ));
    }

    public function lastRendered(?string $chatId = null): ?RenderedTelegramMessage
    {
        $history = $chatId === null ? $this->rendered : $this->renderHistoryFor($chatId);

        return $history === [] ? null : $history[count($history) - 1];
    }

    public function lastRenderedText(?string $chatId = null): ?string
    {
        return $this->lastRendered($chatId)?->text;
    }

    /** @return array<int,array<int,array<string,mixed>>>|null */
    public function lastRenderedKeyboard(?string $chatId = null): ?array
    {
        return $this->lastRendered($chatId)?->keyboard;
    }

    public function lastRenderedMessageId(?string $chatId = null): ?int
    {
        return $this->lastRendered($chatId)?->messageId;
    }

    /** Every `callback_data` currently drawn on the newest message. */
    public function lastRenderedCallbacks(?string $chatId = null): array
    {
        return $this->lastRendered($chatId)?->callbackData() ?? [];
    }

    /**
     * Just the text of everything the sender saw, oldest first.
     *
     * The shape several flow tests want: they join it and search the result,
     * because what they are asserting is "somewhere in this exchange the bot
     * said X", not which call carried it.
     *
     * @return list<string>
     */
    public function renderedTexts(?string $chatId = null): array
    {
        $history = $chatId === null ? $this->rendered : $this->renderHistoryFor($chatId);

        return array_map(fn (RenderedTelegramMessage $m): string => $m->text, $history);
    }

    /** @return list<array{0:string,1:string}> */
    public function renderedPairs(): array
    {
        return array_map(fn (RenderedTelegramMessage $m): array => [$m->chatId, $m->text], $this->rendered);
    }

    /** @return list<array{callbackQueryId:string,text:string}> */
    public function callbackAcknowledgements(): array
    {
        return $this->acknowledgements;
    }

    /** @return array{callbackQueryId:string,text:string}|null */
    public function lastCallbackAcknowledgement(): ?array
    {
        return $this->acknowledgements === [] ? null : $this->acknowledgements[count($this->acknowledgements) - 1];
    }

    /** @return list<array{method:string,arguments:array<int,mixed>}> */
    public function otherCalls(): array
    {
        return $this->otherCalls;
    }

    public function reset(): void
    {
        $this->rendered = [];
        $this->acknowledgements = [];
        $this->otherCalls = [];
    }

    // -----------------------------------------------------------------------
    // Assertions
    // -----------------------------------------------------------------------

    /**
     * Assert the sender saw something matching, whether sent or edited.
     *
     * The matcher takes `(chatId, text, threadId, keyboard)` — the same four
     * values, in the same order, as the `sendMessage()` signature the migrated
     * assertions were written against. That is deliberate: it let 20-odd files
     * move onto this class without any assertion changing its meaning, which is
     * the only way the migration could be shown to be behaviour-neutral.
     */
    public function assertRendered(callable $matcher, ?string $because = null): TelegramRenderAssertion
    {
        $matches = $this->matching($matcher);

        Assert::assertNotSame([], $matches, $because ?? 'no message the sender saw matched. Rendered: '.$this->describe());

        return new TelegramRenderAssertion($matches, $this->describe());
    }

    public function assertNotRendered(callable $matcher, ?string $because = null): void
    {
        $matches = $this->matching($matcher);

        Assert::assertSame([], array_map(
            fn (RenderedTelegramMessage $m): string => $m->method.' '.$m->chatId.': '.$m->text,
            $matches,
        ), $because ?? 'a message matched that should not have been shown to the sender');
    }

    public function assertNothingRendered(?string $chatId = null): void
    {
        $history = $chatId === null ? $this->rendered : $this->renderHistoryFor($chatId);

        Assert::assertSame([], array_map(
            fn (RenderedTelegramMessage $m): string => $m->chatId.': '.$m->text,
            $history,
        ), 'the sender should have seen nothing');
    }

    /**
     * Assert a callback query was acknowledged — Telegram's spinner cleared.
     *
     * Its own assertion rather than part of `assertRendered()`: an acknowledgement
     * is not something the sender reads, and the rule it protects is that a
     * *rejected* tap must still be acknowledged. Folding the two together would
     * let a test pass because the bot said something, when the thing that
     * mattered was that it answered the callback.
     */
    public function assertAcknowledged(callable|string|null $matcher = null, ?int $times = null): void
    {
        $matches = match (true) {
            $matcher === null => $this->acknowledgements,
            is_string($matcher) => array_values(array_filter($this->acknowledgements, fn (array $a): bool => str_contains($a['text'], $matcher))),
            default => array_values(array_filter($this->acknowledgements, fn (array $a): bool => (bool) $matcher($a['callbackQueryId'], $a['text']))),
        };

        Assert::assertNotSame([], $matches, 'no callback query was acknowledged'.(is_string($matcher) ? " with text containing «{$matcher}»" : ''));

        if ($times !== null) {
            Assert::assertCount($times, $matches, 'unexpected number of callback acknowledgements');
        }
    }

    public function assertNotAcknowledged(): void
    {
        Assert::assertSame([], $this->acknowledgements, 'a callback query was acknowledged when none should have been');
    }

    /** @param callable(array<int,mixed>):bool|null $matcher */
    public function assertCalled(string $method, ?callable $matcher = null, ?int $times = null): void
    {
        $matches = array_values(array_filter(
            $this->otherCalls,
            fn (array $call): bool => $call['method'] === $method && ($matcher === null || $matcher($call['arguments'])),
        ));

        Assert::assertNotSame([], $matches, "expected {$method} to have been called");

        if ($times !== null) {
            Assert::assertCount($times, $matches, "unexpected number of {$method} calls");
        }
    }

    public function assertNotCalled(string $method): void
    {
        $matches = array_values(array_filter($this->otherCalls, fn (array $call): bool => $call['method'] === $method));

        Assert::assertSame([], $matches, "{$method} should not have been called");
    }

    /** @return list<RenderedTelegramMessage> */
    private function matching(callable $matcher): array
    {
        return array_values(array_filter(
            $this->rendered,
            fn (RenderedTelegramMessage $m): bool => (bool) $matcher($m->chatId, $m->text, $m->threadId, $m->keyboard, $m),
        ));
    }

    private function describe(): string
    {
        if ($this->rendered === []) {
            return '(nothing was rendered)';
        }

        return implode(' | ', array_map(
            fn (RenderedTelegramMessage $m): string => $m->method.' '.$m->chatId
                .($m->threadId === null ? '' : '#'.$m->threadId)
                .': '.mb_substr($m->text, 0, 80),
            $this->rendered,
        ));
    }
}
