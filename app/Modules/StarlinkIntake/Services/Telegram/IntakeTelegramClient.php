<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\Telegram;

use App\Modules\StarlinkIntake\Models\IntakeRelayThread;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Modules\StarlinkIntake\Models\IntakePartySupervisor;
use App\Modules\StarlinkIntake\Services\IntakeRoutingService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Thread-aware Telegram sendMessage for the intake bot. Separate from
 * StarlinkHelper's client because this is a different bot (different token)
 * and needs message_thread_id support for supergroup topics.
 *
 * Not final: it is the external-boundary seam the tests mock (mirrors
 * StarlinkHelper's TelegramClient).
 */
class IntakeTelegramClient
{
    /** @param array<string,mixed> $config */
    public function __construct(
        private readonly HttpFactory $http,
        private readonly array $config,
    ) {}

    /**
     * @param  array<int,array<int,array<string,mixed>>>|null  $inlineKeyboard
     *                                                                          Telegram inline_keyboard rows; null = no buttons.
     */
    public function sendMessage(int|string $chatId, string $text, ?int $threadId = null, ?array $inlineKeyboard = null, bool $mirrorToRelay = false, ?int $replyToMessageId = null): bool
    {
        return $this->sendMessageDetailed($chatId, $text, $threadId, $inlineKeyboard, $mirrorToRelay, $replyToMessageId)->ok;
    }

    /**
     * @param  array<int,array<int,array<string,mixed>>>|null  $inlineKeyboard
     */
    public function sendMessageDetailed(int|string $chatId, string $text, ?int $threadId = null, ?array $inlineKeyboard = null, bool $mirrorToRelay = false, ?int $replyToMessageId = null): TelegramSendResult
    {
        if ($threadId !== null && $threadId < 1) {
            return TelegramSendResult::failure('invalid_thread_id');
        }
        $token = (string) ($this->config['bot_token'] ?? '');
        if ($token === '') {
            Log::warning('intake.telegram.missing_token');

            return TelegramSendResult::failure('missing_token', 'Telegram bot token is not configured.');
        }

        $url = sprintf('%s/bot%s/sendMessage', rtrim((string) $this->config['api_base_url'], '/'), $token);

        $payload = [
            'chat_id' => $chatId,
            'text' => $text,
            'disable_web_page_preview' => true,
        ];
        if ($threadId !== null) {
            $payload['message_thread_id'] = $threadId;
        }
        if ($inlineKeyboard !== null) {
            // asForm() requires reply_markup as a JSON string.
            $payload['reply_markup'] = json_encode(['inline_keyboard' => $inlineKeyboard]);
        }
        if ($replyToMessageId !== null) {
            /*
             * A visual reply, never an edit: the update lands as a fresh
             * message threaded onto the requester's own confirmation.
             * `allow_sending_without_reply` makes a deleted original degrade
             * to a plain send instead of failing the notification.
             */
            $payload['reply_parameters'] = json_encode([
                'message_id' => $replyToMessageId,
                'allow_sending_without_reply' => true,
            ]);
        }
        // Always plain text — every message embeds user-supplied fields (names,
        // identifiers, notes), so a parse mode would be a markup-injection vector.
        // Intentionally no parse_mode, regardless of config.

        $result = $this->postMessage($url, $payload, $chatId);
        if ($result->ok && $mirrorToRelay) {
            $this->mirrorOutgoingToRelay($chatId, $text);
        }

        return $result;
    }

    /**
     * @param  array<int,array{command:string,description:string}>  $commands
     * @param  array<string,mixed>|null  $scope  Telegram BotCommandScope; null = default (all chats).
     */
    public function setMyCommands(array $commands, ?array $scope = null): bool
    {
        $token = (string) ($this->config['bot_token'] ?? '');
        if ($token === '') {
            Log::warning('intake.telegram.missing_token');

            return false;
        }

        $url = sprintf('%s/bot%s/setMyCommands', rtrim((string) $this->config['api_base_url'], '/'), $token);
        $payload = ['commands' => json_encode($commands)];
        if ($scope !== null) {
            $payload['scope'] = json_encode($scope);
        }

        return $this->post($url, $payload, 'setcommands');
    }

    /**
     * Redraw an existing bot message in place.
     *
     * The wizard's whole point: one message that becomes the next question
     * instead of a new message per step. Returns the same result shape as
     * `sendMessageDetailed()` so the presenter can treat both uniformly.
     *
     * Plain text here too. Every prompt embeds sender-supplied fields, and a
     * parse mode would make those a markup-injection vector — the same reason
     * `sendMessageDetailed()` refuses one regardless of config.
     *
     * @param  array<int,array<int,array<string,string>>>|null  $inlineKeyboard
     */
    public function editMessageText(
        int|string $chatId,
        int $messageId,
        string $text,
        ?array $inlineKeyboard = null,
    ): TelegramSendResult {
        $token = (string) ($this->config['bot_token'] ?? '');
        if ($token === '') {
            Log::warning('intake.telegram.missing_token');

            return TelegramSendResult::failure('missing_token');
        }

        $url = sprintf('%s/bot%s/editMessageText', rtrim((string) $this->config['api_base_url'], '/'), $token);
        $payload = [
            'chat_id' => $chatId,
            'message_id' => $messageId,
            'text' => $text,
        ];
        if ($inlineKeyboard !== null) {
            $payload['reply_markup'] = json_encode(['inline_keyboard' => $inlineKeyboard]);
        }

        $result = $this->postMessage($url, $payload, $chatId);

        /*
         * "message is not modified" is success wearing an error code.
         *
         * Telegram refuses an edit whose text and keyboard already match, which
         * happens legitimately — a repeated tap, a re-render of the same state.
         * Nothing is wrong and the message on screen is already what we wanted,
         * so treating it as a failure would send a duplicate for no reason.
         */
        if (! $result->ok && self::describesUnmodified($result->errorDescription)) {
            return TelegramSendResult::success($messageId);
        }

        return $result;
    }

    /**
     * Is this failure one where the message can no longer be edited at all?
     *
     * Deleted, too old, or never ours. The presenter answers these by sending a
     * fresh message; anything else is an unexpected transport failure and keeps
     * the existing logging path.
     */
    public static function describesUneditable(?string $description): bool
    {
        $text = mb_strtolower((string) $description);

        foreach ([
            'message to edit not found',
            "message can't be edited",
            'message is not accessible',
            'message identifier is not specified',
            'chat not found',
        ] as $needle) {
            if ($text !== '' && str_contains($text, $needle)) {
                return true;
            }
        }

        return false;
    }

    private static function describesUnmodified(?string $description): bool
    {
        return str_contains(mb_strtolower((string) $description), 'message is not modified');
    }

    public function answerCallbackQuery(string $callbackQueryId, string $text = ''): bool
    {
        $token = (string) ($this->config['bot_token'] ?? '');
        if ($token === '') {
            Log::warning('intake.telegram.missing_token');

            return false;
        }

        $url = sprintf('%s/bot%s/answerCallbackQuery', rtrim((string) $this->config['api_base_url'], '/'), $token);

        return $this->post($url, ['callback_query_id' => $callbackQueryId, 'text' => $text], 'callback');
    }

    public function createForumTopic(int|string $chatId, string $name): ?int
    {
        return $this->createForumTopicDetailed($chatId, $name)->topicId;
    }

    /**
     * Create a forum topic, and say honestly whether we know what happened.
     *
     * The `?int` form above cannot: it returns `null` both when Telegram
     * refused and when the connection dropped mid-request. Those need opposite
     * handling — a refusal may be retried, a dropped connection may have left a
     * topic behind that we never saw the id of — and treating the second like
     * the first is how one customer ends up with two conversations.
     *
     * Written out rather than routed through `postMessage` because the id lives
     * in `result.message_thread_id`, not `result.message_id`; the try/catch
     * shape is deliberately identical so the two stay comparable.
     */
    public function createForumTopicDetailed(int|string $chatId, string $name): ForumTopicResult
    {
        $token = (string) ($this->config['bot_token'] ?? '');
        if ($token === '') {
            Log::warning('intake.telegram.missing_token');

            return ForumTopicResult::failure('missing_token');
        }

        $url = sprintf('%s/bot%s/createForumTopic', rtrim((string) $this->config['api_base_url'], '/'), $token);

        try {
            $response = $this->http
                ->timeout((int) ($this->config['request_timeout'] ?? 5))
                ->asForm()
                ->post($url, ['chat_id' => $chatId, 'name' => $name]);

            $json = $response->json();
            $data = is_array($json) ? $json : [];

            if ($response->failed() || ($data['ok'] ?? false) !== true) {
                $code = isset($data['error_code']) ? (string) $data['error_code'] : (string) $response->status();
                Log::warning('intake.telegram.send_failed', ['context' => 'forum-topic', 'status' => $response->status(), 'error_code' => $code]);

                return ForumTopicResult::failure($code, isset($data['description']) ? (string) $data['description'] : null);
            }

            $topicId = $data['result']['message_thread_id'] ?? null;
            if (! is_numeric($topicId) || (int) $topicId <= 0) {
                // A 200 with no usable id. Telegram said yes and told us
                // nothing, so we cannot claim the topic does not exist.
                Log::warning('intake.telegram.transport_uncertain', ['context' => 'forum-topic']);

                return ForumTopicResult::uncertain('missing_thread_id');
            }

            return ForumTopicResult::created((int) $topicId);
        } catch (ConnectionException) {
            // The request may have reached Telegram. This is the case that must
            // never be retried automatically.
            Log::warning('intake.telegram.transport_uncertain', ['context' => 'forum-topic']);

            return ForumTopicResult::uncertain();
        } catch (Throwable $e) {
            Log::error('intake.telegram.exception', ['context' => 'forum-topic', 'exception_class' => $e::class]);

            return ForumTopicResult::uncertain('application_exception');
        }
    }

    public function editMessageReplyMarkupDetailed(int|string $chatId, int $messageId): TelegramSendResult
    {
        $token = (string) ($this->config['bot_token'] ?? '');
        if ($token === '') {
            return TelegramSendResult::failure('missing_token');
        }

        $url = sprintf('%s/bot%s/editMessageReplyMarkup', rtrim((string) $this->config['api_base_url'], '/'), $token);

        return $this->postMessage($url, [
            'chat_id' => $chatId,
            'message_id' => $messageId,
            'reply_markup' => json_encode(['inline_keyboard' => []]),
        ], 'button-cleanup');
    }

    /**
     * Delete one of the bot's own messages. Telegram answers `ok` only when it
     * actually deleted it; anything else — too old, already gone, a dropped
     * connection — is not a deletion, and the caller falls back to editing the
     * message into a tombstone (`RequestOfferCards`).
     */
    public function deleteMessageDetailed(int|string $chatId, int $messageId): TelegramSendResult
    {
        $token = (string) ($this->config['bot_token'] ?? '');
        if ($token === '') {
            return TelegramSendResult::failure('missing_token');
        }

        $url = sprintf('%s/bot%s/deleteMessage', rtrim((string) $this->config['api_base_url'], '/'), $token);

        return $this->postMessage($url, ['chat_id' => $chatId, 'message_id' => $messageId], 'delete-message');
    }

    public function copyMessage(int|string $chatId, int|string $fromChatId, int $messageId, ?int $threadId = null): bool
    {
        return $this->copyMessageDetailed($chatId, $fromChatId, $messageId, $threadId)->ok;
    }

    /**
     * A copy, with the reason it failed preserved.
     *
     * The boolean above cannot distinguish "this forum topic no longer exists"
     * from "the network dropped", and the relay has to: the first is worth
     * recreating a topic for, the second is worth nothing but a retry. Treating
     * them alike is what turned a transient failure into a second topic — and
     * a third — while the operator replies in the abandoned one vanished.
     *
     * `postMessage` already draws that line for `sendMessage`; this is the same
     * line for `copyMessage` rather than a second answer to the same question.
     */
    public function copyMessageDetailed(int|string $chatId, int|string $fromChatId, int $messageId, ?int $threadId = null): TelegramSendResult
    {
        if ($threadId !== null && $threadId < 1) {
            return TelegramSendResult::failure('invalid_thread_id');
        }
        $token = (string) ($this->config['bot_token'] ?? '');
        if ($token === '') {
            Log::warning('intake.telegram.missing_token');

            return TelegramSendResult::failure('missing_token');
        }

        $url = sprintf('%s/bot%s/copyMessage', rtrim((string) $this->config['api_base_url'], '/'), $token);
        $payload = [
            'chat_id' => $chatId,
            'from_chat_id' => $fromChatId,
            'message_id' => $messageId,
        ];
        if ($threadId !== null) {
            $payload['message_thread_id'] = $threadId;
        }

        return $this->postMessage($url, $payload, $fromChatId);
    }

    private function mirrorOutgoingToRelay(int|string $chatId, string $text): void
    {
        $userId = (string) $chatId;
        if (! preg_match('/^\d{1,32}$/', $userId)) {
            return;
        }

        /*
         * Only conversations in groups the active Sender OR Classification
         * Supervisor currently relays to — their Classification's Operators
         * (`RelayBotService` decides the same). A topic left in a group no
         * Operator of theirs links any more — an Operator reassigned, a relay
         * switched off, or the Intake Group conversations went to between
         * 2026-10-16 and 2026-10-22 — records where a conversation WAS and is
         * never written to.
         */
        // Keep the same Sender-first, Supervisor-second identity rule as the
        // inbound/reply relay. A stored thread alone never authorizes delivery.
        $sender = IntakeSender::with('classification.operators.user')->answeringTo($userId)->first();
        $supervisor = $sender === null
            ? IntakePartySupervisor::with('classification.operators.user')->answeringTo($userId)->first()
            : null;
        $participant = $sender ?? $supervisor;
        $chatIds = array_column(app(IntakeRoutingService::class)->relayDestinationsFor($participant?->classification), 'chat_id');
        $threads = $chatIds === [] ? collect() : IntakeRelayThread::where('telegram_user_id', $userId)
            ->whereIn('telegram_chat_id', $chatIds)
            ->where('topic_id', '>', 0)
            ->get();
        if ($threads->isEmpty()) {
            Log::info('intake.relay.outgoing_mirror_skipped', ['reason' => 'missing_thread', 'telegram_user_id' => $userId]);

            return;
        }

        $token = (string) ($this->config['bot_token'] ?? '');
        if ($token === '') {
            return;
        }

        /*
         * A mapping names its own group, or it is not mirrored.
         *
         * This used to fall back to `relay_group_id` when a row carried no
         * chat id, which put one person's conversation into a group chosen by
         * configuration rather than by their routing. A row without a
         * destination is a row we cannot deliver — the same rule the inbound
         * side now follows.
         */
        $url = sprintf('%s/bot%s/sendMessage', rtrim((string) $this->config['api_base_url'], '/'), $token);
        foreach ($threads as $thread) {
            $relayGroupId = (string) $thread->telegram_chat_id;
            if (! preg_match('/^-?\d{1,32}$/', $relayGroupId)) {
                Log::info('intake.relay.outgoing_mirror_skipped', ['reason' => 'missing_group_id', 'telegram_user_id' => $userId, 'thread_id' => $thread->id]);

                continue;
            }

            $this->post($url, [
                'chat_id' => $relayGroupId,
                'message_thread_id' => $thread->topic_id,
                'text' => $text,
                'disable_web_page_preview' => true,
            ], 'relay-mirror');
        }
    }

    /** @param array<string,mixed> $payload */
    private function post(string $url, array $payload, int|string $context): bool
    {
        return $this->postJson($url, $payload, $context) !== null;
    }

    /** @param array<string,mixed> $payload */
    private function postMessage(string $url, array $payload, int|string $context): TelegramSendResult
    {
        try {
            $response = $this->http
                ->timeout((int) ($this->config['request_timeout'] ?? 5))
                ->asForm()
                ->post($url, $payload);

            $json = $response->json();
            $data = is_array($json) ? $json : [];

            if ($response->failed() || ($data['ok'] ?? false) !== true) {
                $code = isset($data['error_code']) ? (string) $data['error_code'] : (string) $response->status();
                $description = isset($data['description']) ? (string) $data['description'] : null;
                Log::warning('intake.telegram.send_failed', ['context' => $context, 'status' => $response->status(), 'error_code' => $code]);

                return TelegramSendResult::failure($code, $description);
            }

            $messageId = $data['result']['message_id'] ?? null;

            return TelegramSendResult::success(is_numeric($messageId) ? (int) $messageId : null);
        } catch (ConnectionException) {
            Log::warning('intake.telegram.transport_uncertain', ['context' => $context]);

            return TelegramSendResult::uncertain();
        } catch (Throwable $e) {
            Log::error('intake.telegram.exception', ['context' => $context, 'exception_class' => $e::class]);

            return TelegramSendResult::failure('application_exception');
        }
    }

    /** @param array<string,mixed> $payload @return array<string,mixed>|null */
    private function postJson(string $url, array $payload, int|string $context): ?array
    {
        try {
            $response = $this->http
                ->timeout((int) ($this->config['request_timeout'] ?? 5))
                ->asForm()
                ->post($url, $payload);

            if ($response->failed()) {
                Log::warning('intake.telegram.send_failed', ['context' => $context, 'status' => $response->status()]);

                return null;
            }

            $json = $response->json();

            return is_array($json) ? $json : [];
        } catch (Throwable $e) {
            Log::error('intake.telegram.exception', ['context' => $context, 'exception_class' => $e::class]);

            return null;
        }
    }
}
