<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\StarlinkIntake\Models\IntakeGroup;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakeParty;
use App\Modules\StarlinkIntake\Models\IntakeRelayThread;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Modules\StarlinkIntake\Services\IntakeBotService;
use App\Modules\StarlinkIntake\Services\Telegram\ForumTopicResult;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeTelegramClient;
use App\Modules\StarlinkIntake\Services\Telegram\RelayBotService;
use App\Modules\StarlinkIntake\Services\Telegram\TelegramSendResult;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Tests\Feature\Concerns\ResolvesClassificationForParty;
use Tests\TestCase;

final class RelayBotServiceTest extends TestCase
{
    use MockeryPHPUnitIntegration;
    use RefreshDatabase;
    use ResolvesClassificationForParty;

    /** @return array<string,mixed> */
    private function privateMessage(string $userId, string $text = 'مرحبا'): array
    {
        return [
            'message_id' => 10,
            'chat' => ['id' => $userId, 'type' => 'private'],
            'from' => ['id' => $userId, 'is_bot' => false, 'first_name' => 'Ali', 'username' => 'ali_user'],
            'text' => $text,
        ];
    }

    public function test_private_message_creates_topic_and_copies_message(): void
    {
        // A real destination: there is no environment fallback to lean on.
        $party = IntakeParty::create(['name' => 'A']);
        $this->conversationGroupFor($party, '-100777');
        IntakeSender::create(['telegram_id' => '500', 'label' => 'Sender A', 'classification_id' => $this->classificationFor($party), 'is_active' => true]);

        $tg = Mockery::mock(IntakeTelegramClient::class);
        $tg->shouldReceive('createForumTopicDetailed')
            ->once()
            ->with('-100777', Mockery::on(fn ($name) => is_string($name) && str_contains($name, 'ali_user')))
            ->andReturn(ForumTopicResult::created(42));
        $tg->shouldReceive('copyMessageDetailed')
            ->once()
            ->with('-100777', '500', 10, 42)
            ->andReturn(TelegramSendResult::success());
        $this->app->instance(IntakeTelegramClient::class, $tg);

        $this->app->make(RelayBotService::class)->handlePrivateMessage($this->privateMessage('500'));

        $this->assertDatabaseHas('intake_relay_threads', ['telegram_user_id' => '500', 'topic_id' => 42]);
    }

    /**
     * A topic Telegram says is GONE is replaced once, in the same group.
     *
     * This used to recreate on any falsy copy, which is the duplicate-topic
     * incident: a dropped connection minted a fresh topic and orphaned the
     * previous one, so the operator replied into a thread nothing mapped.
     * `RelayTopicLifecycleTest` holds the transient cases; this keeps the
     * legitimate recovery.
     */
    public function test_a_deleted_topic_is_recreated_and_retried_once(): void
    {
        $party = IntakeParty::create(['name' => 'A']);
        $this->conversationGroupFor($party, '-100777');
        IntakeSender::create(['telegram_id' => '500', 'label' => 'Sender A', 'classification_id' => $this->classificationFor($party), 'is_active' => true]);
        IntakeRelayThread::create(['telegram_chat_id' => '-100777', 'telegram_user_id' => '500', 'topic_id' => 41]);

        $tg = Mockery::mock(IntakeTelegramClient::class);
        $tg->shouldReceive('copyMessageDetailed')->once()->with('-100777', '500', 10, 41)
            ->andReturn(TelegramSendResult::failure('400', 'Bad Request: message thread not found'));
        $tg->shouldReceive('createForumTopicDetailed')->once()->andReturn(ForumTopicResult::created(42));
        $tg->shouldReceive('copyMessageDetailed')->once()->with('-100777', '500', 10, 42)
            ->andReturn(TelegramSendResult::success());
        $this->app->instance(IntakeTelegramClient::class, $tg);

        $this->app->make(RelayBotService::class)->handlePrivateMessage($this->privateMessage('500'));

        $this->assertDatabaseHas('intake_relay_threads', ['telegram_user_id' => '500', 'topic_id' => 42]);
    }

    public function test_group_topic_text_is_sent_back_to_user(): void
    {
        // The reply direction now checks that the group is still one of this
        // sender's destinations, so the fixture needs the routing that makes
        // it one. A mapping alone is no longer authority.
        $this->routedSender('500', '-100777', '700');
        IntakeRelayThread::create(['telegram_chat_id' => '-100777', 'telegram_user_id' => '500', 'topic_id' => 42]);

        $tg = Mockery::mock(IntakeTelegramClient::class);
        $tg->shouldReceive('sendMessage')->once()->with('500', 'نص الرد')->andReturnTrue();
        $this->app->instance(IntakeTelegramClient::class, $tg);

        $this->app->make(RelayBotService::class)->handleRelayGroupMessage([
            'message_id' => 22,
            'chat' => ['id' => '-100777', 'type' => 'supergroup'],
            'from' => ['id' => '1', 'is_bot' => false],
            'message_thread_id' => 42,
            'text' => 'نص الرد',
        ]);
    }

    /**
     * To the relay group of the Operator serving the Sender's Classification,
     * and only there (restored 2026-10-22). Not the Classification's Intake
     * Group (here -100111) — the 2026-10-16 to 2026-10-22 destination — not
     * another Classification's Operator, and not the environment default.
     */
    public function test_sender_message_routes_to_its_operators_relay_group_only(): void
    {
        config()->set('starlink_intake.relay_group_id', '-100777');
        $partyA = IntakeParty::create(['name' => 'A']);
        $partyB = IntakeParty::create(['name' => 'B']);
        $operatorA = $this->operator('700', '-100444');
        $this->assignOperators($partyA, $operatorA->id);
        $this->requestGroupFor($partyA, '-100111');
        $this->conversationGroupFor($partyB, '-100222');
        IntakeSender::create(['telegram_id' => '500', 'label' => 'Sender A', 'classification_id' => $this->classificationFor($partyA), 'is_active' => true]);

        $tg = Mockery::mock(IntakeTelegramClient::class);
        $tg->shouldReceive('createForumTopicDetailed')->once()->with('-100444', Mockery::type('string'))->andReturn(ForumTopicResult::created(42));
        $tg->shouldReceive('copyMessageDetailed')->once()->with('-100444', '500', 10, 42)->andReturn(TelegramSendResult::success());
        $tg->shouldNotReceive('copyMessageDetailed')->with('-100111', Mockery::any(), Mockery::any(), Mockery::any());
        $tg->shouldNotReceive('copyMessageDetailed')->with('-100222', Mockery::any(), Mockery::any(), Mockery::any());
        $tg->shouldNotReceive('copyMessageDetailed')->with('-100777', Mockery::any(), Mockery::any(), Mockery::any());
        $this->app->instance(IntakeTelegramClient::class, $tg);

        $this->app->make(RelayBotService::class)->handlePrivateMessage($this->privateMessage('500'));

        // The topic belongs to that Operator's group, for that Classification.
        $this->assertDatabaseHas('intake_relay_threads', [
            'telegram_chat_id' => '-100444',
            'telegram_user_id' => '500',
            'topic_id' => 42,
            'operator_id' => $operatorA->id,
            'classification_id' => $this->classificationFor($partyA),
        ]);
    }

    /**
     * Two Operators with their own groups each receive the conversation, one
     * topic in each (restored 2026-10-22: every Operator serving the
     * Classification handles it from their own group).
     */
    public function test_two_assigned_operators_each_receive_the_conversation_in_their_own_group(): void
    {
        $party = IntakeParty::create(['name' => 'A']);
        $operatorA = $this->operator('700', '-100111');
        $operatorC = $this->operator('702', '-100333');
        $this->assignOperators($party, [$operatorA->id, $operatorC->id]);
        IntakeSender::create(['telegram_id' => '500', 'label' => 'Sender A', 'classification_id' => $this->classificationFor($party), 'is_active' => true]);

        $tg = Mockery::mock(IntakeTelegramClient::class);
        $tg->shouldReceive('createForumTopicDetailed')->once()->with('-100111', Mockery::type('string'))->andReturn(ForumTopicResult::created(41));
        $tg->shouldReceive('createForumTopicDetailed')->once()->with('-100333', Mockery::type('string'))->andReturn(ForumTopicResult::created(43));
        $tg->shouldReceive('copyMessageDetailed')->once()->with('-100111', '500', 10, 41)->andReturn(TelegramSendResult::success());
        $tg->shouldReceive('copyMessageDetailed')->once()->with('-100333', '500', 10, 43)->andReturn(TelegramSendResult::success());
        $this->app->instance(IntakeTelegramClient::class, $tg);

        $this->app->make(RelayBotService::class)->handlePrivateMessage($this->privateMessage('500'));

        $this->assertDatabaseCount('intake_relay_threads', 2);
        $this->assertDatabaseHas('intake_relay_threads', ['telegram_chat_id' => '-100111', 'operator_id' => $operatorA->id, 'topic_id' => 41]);
        $this->assertDatabaseHas('intake_relay_threads', ['telegram_chat_id' => '-100333', 'operator_id' => $operatorC->id, 'topic_id' => 43]);
    }

    /**
     * Two Operators who linked the SAME group are one destination: one topic,
     * one copy of each message — never the same message twice in one chat.
     */
    public function test_two_operators_sharing_a_group_mean_one_conversation_there(): void
    {
        $party = IntakeParty::create(['name' => 'A']);
        $this->assignOperators($party, [$this->operator('700', '-100555')->id, $this->operator('702', '-100555')->id]);
        IntakeSender::create(['telegram_id' => '500', 'label' => 'Sender A', 'classification_id' => $this->classificationFor($party), 'is_active' => true]);

        $tg = Mockery::mock(IntakeTelegramClient::class);
        $tg->shouldReceive('createForumTopicDetailed')->once()->with('-100555', Mockery::type('string'))->andReturn(ForumTopicResult::created(42));
        $tg->shouldReceive('copyMessageDetailed')->once()->with('-100555', '500', 10, 42)->andReturn(TelegramSendResult::success());
        $this->app->instance(IntakeTelegramClient::class, $tg);

        $this->app->make(RelayBotService::class)->handlePrivateMessage($this->privateMessage('500'));

        $this->assertDatabaseCount('intake_relay_threads', 1);
    }

    public function test_sender_for_a_different_classification_routes_to_its_own_group(): void
    {
        $partyA = IntakeParty::create(['name' => 'A']);
        $partyB = IntakeParty::create(['name' => 'B']);
        $this->conversationGroupFor($partyA, '-100111');
        $this->conversationGroupFor($partyB, '-100222');
        IntakeSender::create(['telegram_id' => '501', 'label' => 'Sender B', 'classification_id' => $this->classificationFor($partyB), 'is_active' => true]);

        $tg = Mockery::mock(IntakeTelegramClient::class);
        $tg->shouldReceive('createForumTopicDetailed')->once()->with('-100222', Mockery::type('string'))->andReturn(ForumTopicResult::created(52));
        $tg->shouldReceive('copyMessageDetailed')->once()->with('-100222', '501', 10, 52)->andReturn(TelegramSendResult::success());
        $tg->shouldNotReceive('copyMessageDetailed')->with('-100111', Mockery::any(), Mockery::any(), Mockery::any());
        $this->app->instance(IntakeTelegramClient::class, $tg);

        $this->app->make(RelayBotService::class)->handlePrivateMessage($this->privateMessage('501'));
    }

    /**
     * A Classification none of whose Operators has a usable relay group is no
     * destination — not its Intake Group, and not the environment default.
     *
     * This once asserted the default was used: the wrong-group incident, a
     * customer's private conversation in a group belonging to somebody else.
     * The Operator here has a group, switched off; another has none; the
     * Classification's Intake Group is perfectly good and still not used.
     */
    public function test_operators_without_a_usable_relay_group_relay_nowhere(): void
    {
        config()->set('starlink_intake.relay_group_id', '-100777');
        $party = IntakeParty::create(['name' => 'A']);
        $off = $this->operator('700', '-100888');
        $off->forceFill(['relay_enabled' => false])->save();
        $this->assignOperators($party, [$off->id, $this->operator('701', null)->id]);
        $this->requestGroupFor($party, '-100111');
        IntakeSender::create(['telegram_id' => '500', 'label' => 'Sender A', 'classification_id' => $this->classificationFor($party), 'is_active' => true]);
        Log::shouldReceive('warning')->with('intake.relay.destination_missing', Mockery::on(fn ($context) => $context['telegram_user_id'] === '500'
            && $context['reason'] === 'destination_group_missing'))->once();

        $tg = Mockery::mock(IntakeTelegramClient::class);
        $tg->shouldNotReceive('createForumTopicDetailed');
        $tg->shouldNotReceive('copyMessageDetailed');
        $this->app->instance(IntakeTelegramClient::class, $tg);

        $this->app->make(RelayBotService::class)->handlePrivateMessage($this->privateMessage('500'));

        $this->assertDatabaseCount('intake_relay_threads', 0);
    }

    /** The same for a sender with no classification: no destination, no relay. */
    public function test_sender_without_classification_relays_nowhere(): void
    {
        config()->set('starlink_intake.relay_group_id', '-100777');
        IntakeSender::create(['telegram_id' => '500', 'label' => 'Sender A', 'classification_id' => null, 'is_active' => true]);
        Log::shouldReceive('warning')->with('intake.relay.destination_missing', Mockery::on(fn ($context) => $context['telegram_user_id'] === '500'
            && $context['reason'] === 'sender_classification_missing'))->once();

        $tg = Mockery::mock(IntakeTelegramClient::class);
        $tg->shouldNotReceive('createForumTopicDetailed');
        $tg->shouldNotReceive('copyMessageDetailed');
        $this->app->instance(IntakeTelegramClient::class, $tg);

        $this->app->make(RelayBotService::class)->handlePrivateMessage($this->privateMessage('500'));

        $this->assertDatabaseCount('intake_relay_threads', 0);
    }

    public function test_reply_lookup_is_scoped_by_chat_id_and_topic_id(): void
    {
        // Two senders, two groups, the same topic number in each.
        $this->routedSender('500', '-100111', '701');
        $this->routedSender('501', '-100222', '702');
        IntakeRelayThread::create(['telegram_chat_id' => '-100111', 'telegram_user_id' => '500', 'topic_id' => 42]);
        IntakeRelayThread::create(['telegram_chat_id' => '-100222', 'telegram_user_id' => '501', 'topic_id' => 42]);
        $tg = Mockery::mock(IntakeTelegramClient::class);
        $tg->shouldReceive('sendMessage')->once()->with('500', 'رد A')->andReturnTrue();
        $tg->shouldReceive('sendMessage')->once()->with('501', 'رد B')->andReturnTrue();
        $this->app->instance(IntakeTelegramClient::class, $tg);

        $svc = $this->app->make(RelayBotService::class);
        $svc->handleRelayGroupMessage(['message_id' => 1, 'chat' => ['id' => '-100111', 'type' => 'supergroup'], 'from' => ['id' => '1', 'is_bot' => false], 'message_thread_id' => 42, 'text' => 'رد A']);
        $svc->handleRelayGroupMessage(['message_id' => 2, 'chat' => ['id' => '-100222', 'type' => 'supergroup'], 'from' => ['id' => '1', 'is_bot' => false], 'message_thread_id' => 42, 'text' => 'رد B']);
    }

    public function test_unknown_group_topic_logs_warning_and_sends_nothing(): void
    {
        Log::shouldReceive('warning')->with('intake.relay.thread_not_found', ['telegram_chat_id' => '-100999', 'topic_id' => 99, 'reason' => 'topic_mapping_conflict'])->once();
        $tg = Mockery::mock(IntakeTelegramClient::class);
        $tg->shouldNotReceive('sendMessage');
        $this->app->instance(IntakeTelegramClient::class, $tg);

        $this->app->make(RelayBotService::class)->handleRelayGroupMessage([
            'message_id' => 1,
            'chat' => ['id' => '-100999', 'type' => 'supergroup'],
            'from' => ['id' => '1', 'is_bot' => false],
            'message_thread_id' => 99,
            'text' => 'رد',
        ]);
    }

    /**
     * The bot hears every topic of every forum it is in, a Classification's
     * Intake Group included — and an Operator may link that same group as
     * their relay group. Talk in a request topic is nobody's conversation:
     * dropped quietly, never warned about as a lost one — and an unmapped
     * topic that is not a request topic still is (the control).
     */
    public function test_talk_in_a_request_topic_of_the_group_is_ignored_quietly(): void
    {
        $party = IntakeParty::create(['name' => 'A']);
        $groupId = $this->requestGroupFor($party, '-100777');
        IntakeGroup::query()->whereKey($groupId)->update(['thread_fault' => 15]);
        Log::shouldReceive('warning')->with('intake.relay.thread_not_found', Mockery::any())->once();
        $tg = Mockery::mock(IntakeTelegramClient::class);
        $tg->shouldNotReceive('sendMessage');
        $this->app->instance(IntakeTelegramClient::class, $tg);
        $relay = $this->app->make(RelayBotService::class);

        $relay->handleRelayGroupMessage(['message_id' => 1, 'chat' => ['id' => '-100777', 'type' => 'supergroup'], 'from' => ['id' => '1', 'is_bot' => false], 'message_thread_id' => 15, 'text' => 'نقاش في الطلبات']);
        $relay->handleRelayGroupMessage(['message_id' => 2, 'chat' => ['id' => '-100777', 'type' => 'supergroup'], 'from' => ['id' => '1', 'is_bot' => false], 'message_thread_id' => 16, 'text' => 'موضوع لا يعرفه أحد']);
    }

    public function test_private_message_round_trip_is_mirrored_in_order_without_duplicates(): void
    {
        config()->set('starlink_intake.bot_token', 'TOKEN');
        // A real Classification group. The environment default is gone, so an
        // end-to-end round trip needs the destination the routing actually
        // resolves.
        $party = IntakeParty::create(['name' => 'A']);
        $this->conversationGroupFor($party, '-100777');
        IntakeSender::create(['telegram_id' => '500', 'label' => 'Partner', 'classification_id' => $this->classificationFor($party), 'is_active' => true]);

        Http::fake(function ($request) {
            if (str_contains($request->url(), '/createForumTopic')) {
                return Http::response(['ok' => true, 'result' => ['message_thread_id' => 42]]);
            }

            return Http::response(['ok' => true]);
        });

        $this->app->make(IntakeBotService::class)->handle(['message' => $this->privateMessage('500', 'مرحبا')]);

        $records = Http::recorded();
        $calls = $records->map(fn ($record) => [
            'method' => str_contains($record[0]->url(), '/copyMessage') ? 'copyMessage' : 'sendMessage',
            'chat_id' => (string) $record[0]['chat_id'],
            'thread_id' => isset($record[0]['message_thread_id']) ? (int) $record[0]['message_thread_id'] : null,
            'text' => isset($record[0]['text']) ? (string) $record[0]['text'] : null,
            'from_chat_id' => isset($record[0]['from_chat_id']) ? (string) $record[0]['from_chat_id'] : null,
        ])->values()->all();

        $this->assertSame('copyMessage', $calls[1]['method']);
        $this->assertSame('-100777', $calls[1]['chat_id']);
        $this->assertSame(42, $calls[1]['thread_id']);
        $this->assertSame('500', $calls[1]['from_chat_id']);

        $this->assertSame('sendMessage', $calls[2]['method']);
        $this->assertSame('500', $calls[2]['chat_id']);
        $this->assertStringContainsString('بوت الاستقبال', (string) $calls[2]['text']);

        $this->assertSame('sendMessage', $calls[3]['method']);
        $this->assertSame('-100777', $calls[3]['chat_id']);
        $this->assertSame(42, $calls[3]['thread_id']);
        $this->assertStringContainsString('بوت الاستقبال', (string) $calls[3]['text']);

        $this->assertCount(4, $calls); // createForumTopic, incoming copy, user reply, mirrored bot reply.
    }

    /**
     * A sender whose classification really does route to this group.
     *
     * The reply direction re-derives destinations from the sender rather than
     * trusting the stored mapping, so a fixture that only writes a relay thread
     * now describes a conversation nobody is authorised to answer.
     */
    private function routedSender(string $senderTelegramId, string $relayChatId, string $operatorTelegramId): void
    {
        $party = IntakeParty::create(['name' => 'جهة '.$operatorTelegramId]);
        $this->conversationGroupFor($party, $relayChatId);
        IntakeSender::create([
            'telegram_id' => $senderTelegramId,
            'label' => 'Sender '.$senderTelegramId,
            'is_active' => true,
            'classification_id' => $this->classificationFor($party),
        ]);
    }

    private function operator(string $telegramId, ?string $relayChatId): IntakeOperator
    {
        return IntakeOperator::create([
            'user_id' => User::factory()->create()->id,
            'telegram_id' => $telegramId,
            'relay_chat_id' => $relayChatId,
            'relay_enabled' => true,
            'is_active' => true,
        ]);
    }
}
