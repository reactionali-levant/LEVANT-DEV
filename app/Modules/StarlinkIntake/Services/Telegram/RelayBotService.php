<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\Telegram;

use App\Modules\StarlinkIntake\Models\IntakeRelayThread;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Modules\StarlinkIntake\Models\IntakePartySupervisor;
use App\Modules\StarlinkIntake\Services\IntakeRoutingService;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Relay mirror for active Sender or Classification Supervisor private bot DMs.
 * IntakeBotService calls this after participant recognition; the relay itself
 * re-derives the current active identity for inbound copies AND operator replies.
 *
 * Where their support conversation appears is the relay group of each Operator
 * serving their Classification, one topic per Telegram person in each
 * (`IntakeRoutingService::relayDestinationsFor()`; owner, 2026-10-22). Each
 * Operator links their own group on the Operators page (`relay_chat_id`,
 * `relay_enabled`) and answers their Classifications' Senders from it.
 *
 * That was the routing until 2026-10-16, when conversations were moved into
 * the Classification's Intake Group; the owner restored the Operator's group.
 * Topics left in an Intake Group by those six days answer nobody: the reply
 * check below re-derives the destinations, and an Intake Group is not one
 * unless an Operator linked it.
 */
final class RelayBotService
{
    public function __construct(
        private readonly Config $config,
        private readonly IntakeTelegramClient $telegram,
        private readonly IntakeMessageCatalog $messages,
        private readonly IntakeRoutingService $routing,
    ) {}

    /** @param array<string,mixed> $message */
    public function handlePrivateMessage(array $message): bool
    {
        $userId = $this->privateUserId($message);
        $messageId = isset($message['message_id']) && is_numeric($message['message_id']) ? (int) $message['message_id'] : 0;
        if ($userId === null || $messageId <= 0 || ! isset($message['text'])) {
            return false;
        }

        if ($this->tooMany($userId)) {
            $this->telegram->sendMessage($userId, $this->messages->rateLimited(RateLimiter::availableIn($this->rateKey($userId))), mirrorToRelay: true);

            return true;
        }
        RateLimiter::hit($this->rateKey($userId), 60);

        foreach ($this->destinationsForUser($userId) as $destination) {
            $thread = $this->threadFor($userId, $message, $destination['chat_id'], $destination['operator_id'], $destination['classification_id']);
            if ($thread === null) {
                continue;
            }

            $result = $this->telegram->copyMessageDetailed($destination['chat_id'], $userId, $messageId, $thread->topic_id);
            if ($result->ok) {
                continue;
            }

            /*
             * A new topic is created ONLY when Telegram says this one is gone.
             *
             * This used to recreate on any falsy copy, which meant a dropped
             * connection or a rate limit minted a fresh topic and orphaned the
             * previous one — the operator kept replying in a thread the
             * database no longer mapped, and the customer never saw it. Three
             * transient failures, three topics.
             *
             * Everything else — an uncertain transport, a permission error, a
             * rate limit — is logged and left alone. The next message will find
             * the same topic and try again.
             */
            if (! $this->threadIsGone($result)) {
                Log::warning('intake.relay.send_failed', [
                    'telegram_user_id' => $userId,
                    'telegram_chat_id' => $destination['chat_id'],
                    'topic_id' => $thread->topic_id,
                    'reason' => $result->uncertain ? 'relay_send_uncertain' : 'relay_send_failed',
                    'error_code' => $result->errorCode,
                ]);

                continue;
            }

            $fresh = $this->replaceStaleThread($userId, $message, $thread, $destination['operator_id'], $destination['classification_id']);
            if ($fresh !== null) {
                $this->telegram->copyMessageDetailed($destination['chat_id'], $userId, $messageId, $fresh->topic_id);
            }
        }

        return true;
    }

    /**
     * Did Telegram say the forum topic itself no longer exists?
     *
     * The only condition that justifies creating a replacement. Matched on the
     * description because Telegram reports it as a generic 400 — there is no
     * dedicated error code — so the text is the signal available.
     */
    private function threadIsGone(TelegramSendResult $result): bool
    {
        if ($result->uncertain) {
            return false;
        }

        $description = mb_strtolower((string) $result->errorDescription);

        return $description !== ''
            && (str_contains($description, 'thread not found')
                || str_contains($description, 'topic_deleted')
                || str_contains($description, 'topic was deleted')
                || str_contains($description, 'topic is closed'));
    }

    /** @param array<string,mixed> $message */
    public function isRelayGroupMessage(array $message): bool
    {
        $chatId = isset($message['chat']['id']) ? (string) $message['chat']['id'] : '';
        $topicId = isset($message['message_thread_id']) && is_numeric($message['message_thread_id'])
            ? (int) $message['message_thread_id']
            : 0;

        return $this->validRelayChatId($chatId) && $topicId > 0;
    }

    /** @param array<string,mixed> $message */
    public function handleRelayGroupMessage(array $message): void
    {
        if (! $this->isRelayGroupMessage($message)) {
            return;
        }
        if ((bool) ($message['from']['is_bot'] ?? false)) {
            return;
        }

        $fromId = isset($message['from']['id']) ? (string) $message['from']['id'] : '';
        $chatId = isset($message['chat']['id']) ? (string) $message['chat']['id'] : '';
        $topicId = isset($message['message_thread_id']) && is_numeric($message['message_thread_id'])
            ? (int) $message['message_thread_id']
            : 0;
        $text = isset($message['text']) ? trim((string) $message['text']) : '';
        if (! $this->validUserId($fromId) || $topicId <= 0 || $text === '') {
            return;
        }

        /*
         * An operator typed in a forum topic this pair does not map to.
         *
         * Almost always an ORPHANED topic: one the relay created, replaced and
         * stopped pointing at. The reply is dropped — the customer never sees
         * it — which is why the duplicate-topic defect was worse than untidy.
         *
         * The reply is never re-routed. There is no way to know whose
         * conversation an unmapped topic was, and guessing would deliver one
         * person's answer to another.
         */
        $thread = IntakeRelayThread::where('telegram_chat_id', $chatId)->where('topic_id', $topicId)->first();
        if ($thread === null && $this->routing->isRequestTopic($chatId, $topicId)) {
            // Talk in one of the group's request topics: nobody's conversation.
            return;
        }
        if ($thread === null || ! $this->validUserId($thread->telegram_user_id)) {
            Log::warning('intake.relay.thread_not_found', [
                'telegram_chat_id' => $chatId,
                'topic_id' => $topicId,
                'reason' => $thread === null ? 'topic_mapping_conflict' : 'stale_topic_mapping',
            ]);

            return;
        }

        /*
         * The mapping says WHERE this conversation was. It does not say the
         * group may still speak to the customer, and those came apart while the
         * environment fallback existed: conversations were written into a group
         * chosen by configuration rather than by the sender's routing.
         *
         * Those rows are kept on purpose — they are the audit trail for
         * repairing this — so the row cannot be the authority. The destination
         * set is re-derived from the sender's CURRENT classification, and a
         * group outside it is inert: the topic stays visible in Telegram, and
         * nothing it says reaches the customer.
         *
         * Refused, never re-routed. Delivering an operator's reply to a
         * conversation they were not part of is the failure this whole
         * workstream exists to prevent.
         */
        $resolved = $this->resolveDestinations((string) $thread->telegram_user_id);
        $authorized = array_column($resolved['destinations'], 'chat_id');
        if (! in_array($chatId, $authorized, true)) {
            Log::warning('intake.relay.stale_destination_reply_blocked', [
                'telegram_chat_id' => $chatId,
                'topic_id' => $topicId,
                'telegram_user_id' => (string) $thread->telegram_user_id,
                'sender_id' => $resolved['sender_id'],
                'classification_id' => $resolved['classification_id'],
                'reason' => 'destination_no_longer_authorized',
            ]);

            return;
        }

        $this->telegram->sendMessage($thread->telegram_user_id, $text);
    }

    public function mirrorBotMessage(string $userId, string $text): void
    {
        if (! $this->validUserId($userId)) {
            return;
        }

        $this->mirrorInto($userId, $text, $this->destinationsForUser($userId));
    }

    /**
     * Mirror a bot message about a filed request only into the requester's
     * current Classification relay, using one destination resolution.
     */
    public function mirrorBotMessageForClassification(string $userId, string $text, int $classificationId): void
    {
        $this->mirrorInto($userId, $text, $this->destinationsOfClassification($userId, $classificationId));
    }

    /**
     * Mirror a later requester notice only into an already-existing topic in
     * the same Classification. Private delivery has already succeeded.
     */
    public function mirrorNoticeForClassification(string $userId, string $text, int $classificationId): void
    {
        $chatIds = array_values(array_unique(array_column(
            $this->destinationsOfClassification($userId, $classificationId),
            'chat_id',
        )));
        if ($chatIds === []) {
            return;
        }

        $threads = IntakeRelayThread::query()
            ->where('telegram_user_id', $userId)
            ->whereIn('telegram_chat_id', $chatIds)
            ->where('topic_id', '>', 0)
            ->get();

        if ($threads->isEmpty()) {
            Log::info('intake.relay.outgoing_mirror_skipped', [
                'reason' => 'missing_thread',
                'telegram_user_id' => $userId,
            ]);

            return;
        }

        foreach ($threads as $thread) {
            $this->telegram->sendMessage((string) $thread->telegram_chat_id, $text, (int) $thread->topic_id);
        }
    }

    /**
     * Compare the request Classification and choose delivery destinations from
     * the same authoritative resolution. Never check then resolve again.
     *
     * @return array<int,array{chat_id:string,operator_id:int|null,classification_id:int|null,source:string}>
     */
    private function destinationsOfClassification(string $userId, int $classificationId): array
    {
        if (! $this->validUserId($userId)) {
            return [];
        }

        $resolved = $this->resolveDestinations($userId);
        if ($resolved['destinations'] === [] || (int) $resolved['classification_id'] !== $classificationId) {
            Log::info('intake.relay.request_mirror_skipped', [
                'telegram_user_id' => $userId,
                'reason' => $resolved['destinations'] === [] ? 'no_relay' : 'other_classification',
            ]);

            return [];
        }

        return $resolved['destinations'];
    }

    /** @param array<int,array{chat_id:string,operator_id:int|null,classification_id:int|null,source:string}> $destinations */
    private function mirrorInto(string $userId, string $text, array $destinations): void
    {
        $message = ['from' => ['id' => $userId]];

        foreach ($destinations as $destination) {
            $thread = $this->threadFor(
                $userId,
                $message,
                $destination['chat_id'],
                $destination['operator_id'],
                $destination['classification_id'],
            );
            if ($thread === null) {
                continue;
            }

            $this->telegram->sendMessage($destination['chat_id'], $text, $thread->topic_id);
        }
    }

    /**
     * @return array<int,array{chat_id:string,operator_id:int|null,party_id:int|null,source:string}>
     */
    private function destinationsForUser(string $userId): array
    {
        $resolved = $this->resolveDestinations($userId);
        if ($resolved['destinations'] === []) {
            return $this->noDestination(
                (string) $resolved['reason'],
                $userId,
                $resolved['sender_id'],
                $resolved['classification_id'],
            );
        }

        return $resolved['destinations'];
    }

    /**
     * Where this active Sender or Classification Supervisor conversation may appear, right now.
     *
     * The single authority for BOTH directions, and it has to be: the inbound
     * side asks "where may I mirror this", the reply side asks "may this group
     * still speak to this person", and those are the same question. Answering
     * them from two places is how one of them ends up trusting a stored row.
     *
     * Derived every time from the requester's current Classification. Nothing is
     * read from `intake_relay_threads` — a mapping records where a conversation
     * WAS, which is exactly what must not confer authority.
     *
     * Silent: callers log the reason that fits their own direction.
     *
     * @return array{destinations: array<int,array{chat_id:string,operator_id:int|null,classification_id:int|null,source:string}>, reason: string|null, sender_id: int|null, classification_id: int|null}
     */
    private function resolveDestinations(string $userId): array
    {
        $none = static fn (string $reason, ?int $senderId, ?int $classificationId): array => [
            'destinations' => [],
            'reason' => $reason,
            'sender_id' => $senderId,
            'classification_id' => $classificationId,
        ];

        // Match IntakeBotService's participant precedence: a chat with a valid
        // Sender identity uses its Sender Classification. A Classification
        // Supervisor without a Sender record uses their own live one. Never
        // infer a Classification from a stored relay topic or another role.
        $sender = IntakeSender::with('classification.operators.user')->answeringTo($userId)->first();
        $supervisor = $sender === null
            ? IntakePartySupervisor::with('classification.operators.user')->answeringTo($userId)->first()
            : null;
        $participant = $sender ?? $supervisor;

        if ($participant === null) {
            return $none('sender_not_found', null, null);
        }
        if ($participant->classification_id === null || $participant->classification === null) {
            return $none(
                $sender !== null ? 'sender_classification_missing' : 'supervisor_classification_missing',
                $sender?->id,
                null,
            );
        }

        /*
         * Only the relay groups of Operators serving the participant's CURRENT
         * Classification. Missing destination is a safe refusal: never use
         * their Intake Group, the environment fallback, or another scope.
         */
        $relays = $this->routing->relayDestinationsFor($participant->classification);
        if ($relays === []) {
            return $none('destination_group_missing', $sender?->id, $participant->classification_id);
        }

        return [
            'destinations' => array_map(static fn (array $relay): array => [
                'chat_id' => $relay['chat_id'],
                'operator_id' => $relay['operator_id'],
                'classification_id' => $participant->classification_id,
                'source' => 'operator_relay_group',
            ], $relays),
            'reason' => null,
            'sender_id' => $sender?->id,
            'classification_id' => $participant->classification_id,
        ];
    }

    /**
     * No destination: the relay stops here.
     *
     * This used to answer with `starlink_intake.relay_group_id` — one
     * configured group standing in for whichever one was missing. A newly added
     * classification has no operator relay group yet, which is an ordinary
     * state, so the ordinary outcome was that a customer's private messages and
     * the operator replies to them appeared in a group belonging to somebody
     * else. (A Classification none of whose Operators has a relay group is
     * the same ordinary, fail-closed state.) There is no safe default here: a
     * destination is either the one this sender routes to or it is wrong.
     *
     * So the answer is an empty list. Nothing is sent, no topic is created, no
     * mapping is written, and the reason is loud enough in the log to be an
     * administrative task rather than a mystery.
     *
     * @return array<int,array{chat_id:string,operator_id:int|null,classification_id:int|null,source:string}>
     */
    private function noDestination(string $reason, string $userId, ?int $senderId, ?int $classificationId): array
    {
        Log::warning('intake.relay.destination_missing', [
            'sender_id' => $senderId,
            'classification_id' => $classificationId,
            'telegram_user_id' => $userId,
            'reason' => $reason,
        ]);

        return [];
    }

    /** @param array<string,mixed> $message */
    private function threadFor(string $userId, array $message, string $chatId, ?int $operatorId, ?int $classificationId): ?IntakeRelayThread
    {
        $thread = IntakeRelayThread::where('telegram_chat_id', $chatId)->where('telegram_user_id', $userId)->first();
        if ($thread === null) {
            return $this->createThread($userId, $message, $chatId, $operatorId, $classificationId);
        }
        if ($thread->topic_id > 0) {
            return $thread;
        }

        /*
         * A placeholder with no topic. Never reclaimed automatically, at any
         * age.
         *
         * This once waited out a grace period and then created a replacement,
         * on the reasoning that a claim older than the request timeout must
         * belong to a worker that died. The reasoning was wrong in the way that
         * matters: whether the worker died or the connection dropped, the
         * unanswerable question is the same — did Telegram create the topic
         * before we lost contact? A timeout says how long ago the call was, not
         * what came of it, and creating on that guess is precisely how one
         * sender acquires several topics.
         *
         * So the conversation is contained instead: it stays still, the audit
         * reports it as `placeholder_topic`, and a person resolves it. A blocked
         * conversation somebody can see is better than a duplicated one nobody
         * can.
         */
        return null;
    }

    /**
     * Replace a topic Telegram says is gone — once, in the SAME group.
     *
     * The claim is a compare-and-swap on the topic id: only the caller that
     * moves the row from the stale value to the placeholder may create a
     * replacement, so two workers discovering the same dead topic produce one
     * new one rather than two. Losers skip the message; the next one finds the
     * replacement.
     *
     * The destination is never re-derived here. A stale mapping is a reason to
     * rebuild a topic, never a reason to look for another group.
     */
    private function replaceStaleThread(
        string $userId,
        array $message,
        IntakeRelayThread $stale,
        ?int $operatorId,
        ?int $classificationId,
    ): ?IntakeRelayThread {
        $chatId = (string) $stale->telegram_chat_id;

        $claimed = IntakeRelayThread::where('id', $stale->id)
            ->where('topic_id', $stale->topic_id)
            ->update(['topic_id' => 0]);
        if ($claimed !== 1) {
            return null;
        }

        Log::warning('intake.relay.stale_topic_replaced', [
            'telegram_user_id' => $userId,
            'telegram_chat_id' => $chatId,
            'topic_id' => $stale->topic_id,
            'reason' => 'stale_topic_mapping',
        ]);

        return $this->createThread($userId, $message, $chatId, $operatorId, $classificationId, true);
    }

    /** @param array<string,mixed> $message */
    private function createThread(string $userId, array $message, string $chatId, ?int $operatorId, ?int $classificationId, bool $replace = false): ?IntakeRelayThread
    {
        if (! $this->validRelayChatId($chatId)) {
            return null;
        }

        if (! $replace) {
            try {
                IntakeRelayThread::create([
                    'telegram_chat_id' => $chatId,
                    'telegram_user_id' => $userId,
                    'topic_id' => 0,
                    'operator_id' => $operatorId,
                    'classification_id' => $classificationId,
                ]);
            } catch (QueryException) {
                $existing = IntakeRelayThread::where('telegram_chat_id', $chatId)->where('telegram_user_id', $userId)->first();

                return $existing !== null && $existing->topic_id > 0 ? $existing : null;
            }
        }

        $from = is_array($message['from'] ?? null) ? $message['from'] : [];
        $created = $this->telegram->createForumTopicDetailed(
            $chatId,
            $this->messages->relayTopicName(
                isset($from['first_name']) ? (string) $from['first_name'] : null,
                isset($from['last_name']) ? (string) $from['last_name'] : null,
                isset($from['username']) ? (string) $from['username'] : null,
                $userId,
            ),
        );

        if (! $created->isCreated()) {
            /*
             * Whether the claim may be released depends entirely on whether we
             * KNOW what Telegram did.
             *
             * A refusal is knowledge: no topic exists, so the claim is released
             * and a later message may try again.
             *
             * A dropped connection is not. Telegram may have created the topic
             * and we never saw the id. Releasing the claim there would let the
             * next message create a second topic beside one that already
             * exists — one customer, two conversations, which is the incident.
             * There is no idempotency key and no way to ask Telegram what it
             * did, so the honest move is to stop: the claim stays as an inert
             * placeholder, the audit reports it as `placeholder_topic`, and a
             * person resolves it.
             */
            if ($created->uncertain) {
                Log::warning('intake.relay.topic_create_outcome_uncertain', [
                    'telegram_user_id' => $userId,
                    'telegram_chat_id' => $chatId,
                    'error_code' => $created->errorCode,
                    'reason' => 'topic_create_outcome_uncertain',
                ]);

                return null;
            }

            Log::warning('intake.relay.topic_create_failed', [
                'telegram_user_id' => $userId,
                'telegram_chat_id' => $chatId,
                'error_code' => $created->errorCode,
                'reason' => 'topic_create_failed',
            ]);
            IntakeRelayThread::where('telegram_chat_id', $chatId)->where('telegram_user_id', $userId)->where('topic_id', 0)->delete();

            return null;
        }

        $topicId = (int) $created->topicId;

        $thread = IntakeRelayThread::where('telegram_chat_id', $chatId)->where('telegram_user_id', $userId)->first();
        if ($thread === null) {
            return null;
        }
        $thread->forceFill([
            'topic_id' => $topicId,
            'operator_id' => $operatorId,
            'classification_id' => $classificationId,
        ])->save();

        return $thread;
    }

    /** @param array<string,mixed> $message */
    private function privateUserId(array $message): ?string
    {
        if (($message['chat']['type'] ?? '') !== 'private') {
            return null;
        }

        $chatId = isset($message['chat']['id']) ? (string) $message['chat']['id'] : '';
        $fromId = isset($message['from']['id']) ? (string) $message['from']['id'] : '';
        if (! $this->validUserId($chatId) || ! $this->validUserId($fromId) || $chatId !== $fromId) {
            return null;
        }

        return $chatId;
    }

    private function validUserId(string $id): bool
    {
        return preg_match('/^\d{1,32}$/', $id) === 1;
    }

    private function validRelayChatId(string $id): bool
    {
        return preg_match('/^-?\d{1,32}$/', $id) === 1;
    }

    private function rateKey(string $telegramUserId): string
    {
        return 'intake-relay:'.$telegramUserId;
    }

    private function tooMany(string $telegramUserId): bool
    {
        $perMinute = (int) $this->config->get('starlink_intake.rate_limit.per_minute', 12);

        return RateLimiter::tooManyAttempts($this->rateKey($telegramUserId), $perMinute);
    }
}
