<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakeParty;
use App\Modules\StarlinkIntake\Models\IntakeRelayThread;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Modules\StarlinkIntake\Services\IntakeRoutingService;
use App\Modules\StarlinkIntake\Services\Telegram\ForumTopicResult;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeTelegramClient;
use App\Modules\StarlinkIntake\Services\Telegram\RelayBotService;
use App\Modules\StarlinkIntake\Services\Telegram\TelegramSendResult;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Concerns\ResolvesClassificationForParty;
use Tests\TestCase;

/**
 * Where a private conversation is allowed to appear, and how many topics it gets.
 *
 * ## The rule (owner, 2026-10-22)
 *
 * A private conversation is mirrored into the relay group of every eligible
 * Operator serving the sender's CURRENT Classification
 * (`intake_operators.relay_chat_id` with `relay_enabled`) — one topic per
 * group, and two Operators who linked the same group are one destination. An
 * Operator serving several Classifications receives all of them in their one
 * group, on purpose. With no eligible Operator group, the relay is skipped: no
 * Telegram call, no topic, no mapping, and above all no other group — not the
 * Classification's Intake Group, where its requests go and where conversations
 * went from 2026-10-16 until the owner restored the Operator's group. These
 * tests pin that by giving Classifications Intake Groups the conversation must
 * never reach.
 *
 * Before that, it fell back to `starlink_intake.relay_group_id` when a
 * Classification had no group yet — the ordinary state of a new one — and a
 * customer's private messages, and the replies to them, appeared in a group
 * belonging to somebody else.
 *
 * ## And how many topics
 *
 * One active topic per (group, sender): one conversation, one place. Two
 * topics in one group is what a transient Telegram failure used to produce —
 * see `RelayTopicLifecycleTest`.
 */
final class RelayDestinationRoutingTest extends TestCase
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

    private function party(string $name): IntakeParty
    {
        return IntakeParty::create(['name' => $name, 'is_active' => true]);
    }

    /** An Operator of the party's Classification, with a legacy relay group of its own. */
    private function operatorFor(IntakeParty $party, ?string $relayChatId, string $telegramId): IntakeOperator
    {
        $user = User::factory()->create();
        $operator = IntakeOperator::create([
            'user_id' => $user->id,
            'telegram_id' => $telegramId,
            'relay_chat_id' => $relayChatId,
            'relay_enabled' => true,
            'is_active' => true,
        ]);
        $this->assignOperators($party, (int) $operator->id);

        return $operator;
    }

    private function sender(IntakeParty $party, string $telegramId): IntakeSender
    {
        return IntakeSender::create([
            'telegram_id' => $telegramId,
            'label' => 'Sender A',
            'is_active' => true,
            'party_id' => $party->id,
            'classification_id' => $this->classificationFor($party),
        ]);
    }

    // ---- 5 & 9. a classification with no group relays nowhere --------------

    /**
     * A newly added classification has no operator relay group yet. That is an
     * ordinary state, and the safe answer is silence.
     *
     * No `createForumTopic`, no `copyMessage`, no mapping row — and crucially no
     * consultation of the environment default. The bot still processed the
     * update; it simply had nowhere legitimate to mirror it.
     */
    public function test_a_classification_with_no_relay_group_relays_nowhere(): void
    {
        // Configured, and deliberately ignored by this workflow.
        config()->set('starlink_intake.relay_group_id', '-100777');

        $party = $this->party('تصنيف جديد');
        $this->sender($party, '500');

        $tg = Mockery::mock(IntakeTelegramClient::class);
        $tg->shouldNotReceive('createForumTopicDetailed');
        $tg->shouldNotReceive('copyMessage');
        $tg->shouldNotReceive('copyMessageDetailed');
        $tg->shouldNotReceive('sendMessage');
        $this->app->instance(IntakeTelegramClient::class, $tg);

        $handled = $this->app->make(RelayBotService::class)->handlePrivateMessage($this->privateMessage('500'));

        // The update is still handled: this is a safety success, not an error.
        $this->assertTrue($handled);
        $this->assertDatabaseCount('intake_relay_threads', 0);
    }

    /** The same, for a sender the relay has never heard of. */
    public function test_an_unknown_sender_relays_nowhere(): void
    {
        config()->set('starlink_intake.relay_group_id', '-100777');

        $tg = Mockery::mock(IntakeTelegramClient::class);
        $tg->shouldNotReceive('createForumTopicDetailed');
        $tg->shouldNotReceive('copyMessage');
        $tg->shouldNotReceive('copyMessageDetailed');
        $this->app->instance(IntakeTelegramClient::class, $tg);

        $this->app->make(RelayBotService::class)->handlePrivateMessage($this->privateMessage('999'));

        $this->assertDatabaseCount('intake_relay_threads', 0);
    }

    /** And for a sender whose classification link is missing. */
    public function test_a_sender_without_a_classification_relays_nowhere(): void
    {
        config()->set('starlink_intake.relay_group_id', '-100777');

        IntakeSender::create([
            'telegram_id' => '500',
            'label' => 'Sender A',
            'is_active' => true,
            'party_id' => null,
            'classification_id' => null,
        ]);

        $tg = Mockery::mock(IntakeTelegramClient::class);
        $tg->shouldNotReceive('createForumTopicDetailed');
        $tg->shouldNotReceive('copyMessage');
        $tg->shouldNotReceive('copyMessageDetailed');
        $this->app->instance(IntakeTelegramClient::class, $tg);

        $this->app->make(RelayBotService::class)->handlePrivateMessage($this->privateMessage('500'));

        $this->assertDatabaseCount('intake_relay_threads', 0);
    }

    // ---- 6 & 10 & 17. never another operator's group -----------------------

    /**
     * The hard invariant: another classification's perfectly valid group is
     * still not this sender's destination.
     *
     * Group B exists, is active, is the ONLY configured relay group, and is
     * also the environment default. None of that makes it a destination for a
     * sender routed to A.
     */
    public function test_a_sender_is_never_relayed_into_another_classifications_group(): void
    {
        $partyB = $this->party('تصنيف ب');
        $this->conversationGroupFor($partyB, '-100888');
        config()->set('starlink_intake.relay_group_id', '-100888');

        $partyA = $this->party('تصنيف أ');
        $this->sender($partyA, '500');

        $tg = Mockery::mock(IntakeTelegramClient::class);
        $tg->shouldNotReceive('createForumTopicDetailed');
        $tg->shouldNotReceive('copyMessage');
        $tg->shouldNotReceive('copyMessageDetailed');
        $this->app->instance(IntakeTelegramClient::class, $tg);

        $this->app->make(RelayBotService::class)->handlePrivateMessage($this->privateMessage('500'));

        $this->assertDatabaseMissing('intake_relay_threads', ['telegram_chat_id' => '-100888']);
        $this->assertDatabaseCount('intake_relay_threads', 0);
    }

    /**
     * An Operator whose relay is switched off is not a destination, and does
     * not make the sender fall through to anything else: not the
     * Classification's Intake Group (from 2026-10-16 to 2026-10-22 the
     * destination, here -100111), not the environment default.
     */
    public function test_a_switched_off_operator_relay_falls_through_to_nothing(): void
    {
        config()->set('starlink_intake.relay_group_id', '-100777');

        $party = $this->party('تصنيف أ');
        $this->operatorFor($party, '-100999', '9002')->forceFill(['relay_enabled' => false])->save();
        $this->requestGroupFor($party, '-100111');
        $this->sender($party, '500');

        $tg = Mockery::mock(IntakeTelegramClient::class);
        $tg->shouldNotReceive('createForumTopicDetailed');
        $tg->shouldNotReceive('copyMessage');
        $tg->shouldNotReceive('copyMessageDetailed');
        $this->app->instance(IntakeTelegramClient::class, $tg);

        $this->app->make(RelayBotService::class)->handlePrivateMessage($this->privateMessage('500'));

        $this->assertDatabaseCount('intake_relay_threads', 0);
    }

    // ---- 2. the ordinary path still works ----------------------------------

    public function test_the_operators_group_receives_exactly_one_topic(): void
    {
        $party = $this->party('تصنيف أ');
        $this->operatorFor($party, '-100999', '9003');
        // Requests go here; conversations never do.
        $this->requestGroupFor($party, '-100111');
        $this->sender($party, '500');

        $tg = Mockery::mock(IntakeTelegramClient::class);
        $tg->shouldReceive('createForumTopicDetailed')->once()->with('-100999', Mockery::any())->andReturn(ForumTopicResult::created(42));
        $tg->shouldReceive('copyMessageDetailed')->once()
            ->with('-100999', '500', 10, 42)
            ->andReturn(TelegramSendResult::success());
        $this->app->instance(IntakeTelegramClient::class, $tg);

        $this->app->make(RelayBotService::class)->handlePrivateMessage($this->privateMessage('500'));

        $this->assertDatabaseHas('intake_relay_threads', [
            'telegram_chat_id' => '-100999',
            'telegram_user_id' => '500',
            'topic_id' => 42,
        ]);
        $this->assertDatabaseCount('intake_relay_threads', 1);
    }

    /**
     * Two Operators with their own relay groups each get the conversation, one
     * topic per group — the Classification's Intake Group gets nothing.
     */
    public function test_two_operators_each_get_their_own_topic_and_the_intake_group_none(): void
    {
        $party = $this->party('تصنيف أ');
        $this->operatorFor($party, '-100111', '9004');
        $this->operatorFor($party, '-100222', '9005');
        $this->requestGroupFor($party, '-100333');
        $this->sender($party, '500');

        $tg = Mockery::mock(IntakeTelegramClient::class);
        $tg->shouldReceive('createForumTopicDetailed')->once()->with('-100111', Mockery::any())->andReturn(ForumTopicResult::created(41));
        $tg->shouldReceive('createForumTopicDetailed')->once()->with('-100222', Mockery::any())->andReturn(ForumTopicResult::created(42));
        $tg->shouldReceive('copyMessageDetailed')->once()->with('-100111', '500', 10, 41)->andReturn(TelegramSendResult::success());
        $tg->shouldReceive('copyMessageDetailed')->once()->with('-100222', '500', 10, 42)->andReturn(TelegramSendResult::success());
        $tg->shouldNotReceive('copyMessageDetailed')->with('-100333', Mockery::any(), Mockery::any(), Mockery::any());
        $this->app->instance(IntakeTelegramClient::class, $tg);

        $this->app->make(RelayBotService::class)->handlePrivateMessage($this->privateMessage('500'));

        $this->assertDatabaseCount('intake_relay_threads', 2);
        $this->assertDatabaseMissing('intake_relay_threads', ['telegram_chat_id' => '-100333']);
    }

    /**
     * One Operator serving several Classifications handles all their
     * conversations in their one group — intended (owner, 2026-10-22) — while
     * a Classification they do not serve never reaches it.
     */
    public function test_one_operator_serving_several_classifications_gets_all_their_conversations_in_one_group(): void
    {
        $partyA = $this->party('تصنيف أ');
        $partyB = $this->party('تصنيف ب');
        $partyC = $this->party('تصنيف ج');
        $operator = $this->operatorFor($partyA, '-100111', '9010');
        $this->assignOperators($partyB, (int) $operator->id);
        $this->operatorFor($partyC, '-100333', '9011');
        $this->sender($partyA, '500');
        IntakeSender::create(['telegram_id' => '501', 'label' => 'Sender B', 'is_active' => true, 'classification_id' => $this->classificationFor($partyB)]);
        IntakeSender::create(['telegram_id' => '502', 'label' => 'Sender C', 'is_active' => true, 'classification_id' => $this->classificationFor($partyC)]);

        $tg = Mockery::mock(IntakeTelegramClient::class);
        $tg->shouldReceive('createForumTopicDetailed')->with('-100111', Mockery::any())->twice()->andReturn(ForumTopicResult::created(41), ForumTopicResult::created(42));
        $tg->shouldReceive('createForumTopicDetailed')->with('-100333', Mockery::any())->once()->andReturn(ForumTopicResult::created(43));
        $tg->shouldReceive('copyMessageDetailed')->once()->with('-100111', '500', 10, 41)->andReturn(TelegramSendResult::success());
        $tg->shouldReceive('copyMessageDetailed')->once()->with('-100111', '501', 10, 42)->andReturn(TelegramSendResult::success());
        $tg->shouldReceive('copyMessageDetailed')->once()->with('-100333', '502', 10, 43)->andReturn(TelegramSendResult::success());
        $this->app->instance(IntakeTelegramClient::class, $tg);

        $relay = $this->app->make(RelayBotService::class);
        foreach (['500', '501', '502'] as $sender) {
            $relay->handlePrivateMessage($this->privateMessage($sender));
        }

        $this->assertDatabaseMissing('intake_relay_threads', ['telegram_chat_id' => '-100111', 'telegram_user_id' => '502']);
    }

    /**
     * The Operator must still serve the Classification, be active, and have a
     * person behind the row who may still act. Each failure removes the
     * destination the moment it happens; nothing takes its place — the
     * Classification's Intake Group (-100777) is right there and unused.
     */
    #[DataProvider('ineligibleOperators')]
    public function test_an_operator_who_no_longer_serves_or_may_not_act_is_no_destination(string $case): void
    {
        $party = $this->party('تصنيف أ');
        $operator = $this->operatorFor($party, '-100999', '9020');
        $this->requestGroupFor($party, '-100777');
        $this->sender($party, '500');

        match ($case) {
            'unassigned' => DB::table('intake_operator_party')->where('intake_operator_id', $operator->id)->delete(),
            'inactive' => $operator->forceFill(['is_active' => false])->save(),
            'user_disabled' => $operator->user->forceFill(['disabled_at' => now()])->save(),
            'user_deleted' => $operator->user->forceFill(['deleted_at' => now()])->save(),
            // A legacy row can carry anything; only a well-formed chat id is a
            // group the bot can post to.
            'malformed_chat' => $operator->forceFill(['relay_chat_id' => 'not-a-chat'])->save(),
        };

        $tg = Mockery::mock(IntakeTelegramClient::class);
        $tg->shouldNotReceive('createForumTopicDetailed');
        $tg->shouldNotReceive('copyMessageDetailed');
        $this->app->instance(IntakeTelegramClient::class, $tg);
        Log::spy();

        $this->app->make(RelayBotService::class)->handlePrivateMessage($this->privateMessage('500'));

        $this->assertDatabaseCount('intake_relay_threads', 0);
        // Skipped loudly: a configuration problem an administrator can see.
        Log::shouldHaveReceived('warning')->with('intake.relay.destination_missing', Mockery::on(
            fn (array $context): bool => $context['reason'] === 'destination_group_missing' && $context['telegram_user_id'] === '500',
        ))->once();
    }

    /** @return array<string,array{string}> */
    public static function ineligibleOperators(): array
    {
        return [
            'assignment revoked' => ['unassigned'],
            'Operator switched off' => ['inactive'],
            'user disabled' => ['user_disabled'],
            'user deleted' => ['user_deleted'],
            'relay chat malformed' => ['malformed_chat'],
        ];
    }

    /**
     * The two streams are independent: a Classification's formal requests go
     * to its Intake Group whatever its Operators' relay groups are, and its
     * conversations go to those relay groups whatever its Intake Group is.
     * Neither setting ever answers for the other.
     */
    public function test_requests_use_the_intake_group_and_conversations_the_operator_groups(): void
    {
        $party = $this->party('تصنيف أ');
        $this->operatorFor($party, '-100999', '9030');
        $this->requestGroupFor($party, '-100111');
        $classification = Classification::query()->findOrFail($this->classificationFor($party));
        $routing = $this->app->make(IntakeRoutingService::class);

        $this->assertSame('-100111', $routing->destinationFor($classification, 'fault')?->chatId);
        $this->assertSame(['-100999'], array_column($routing->relayDestinationsFor($classification), 'chat_id'));

        // No Intake Group: requests go nowhere, conversations still go.
        $classification->forceFill(['intake_group_id' => null])->save();
        $classification->unsetRelation('group');
        $this->assertNull($routing->destinationFor($classification, 'fault'));
        $this->assertSame(['-100999'], array_column($routing->relayDestinationsFor($classification), 'chat_id'));
    }

    // ---- 1. an existing topic is reused ------------------------------------

    public function test_an_existing_topic_is_reused_and_nothing_is_created(): void
    {
        $party = $this->party('تصنيف أ');
        $this->conversationGroupFor($party, '-100111');
        $this->sender($party, '500');
        IntakeRelayThread::create(['telegram_chat_id' => '-100111', 'telegram_user_id' => '500', 'topic_id' => 42]);

        $tg = Mockery::mock(IntakeTelegramClient::class);
        $tg->shouldNotReceive('createForumTopicDetailed');
        $tg->shouldReceive('copyMessageDetailed')->once()->with('-100111', '500', 10, 42)->andReturn(TelegramSendResult::success());
        $this->app->instance(IntakeTelegramClient::class, $tg);

        $this->app->make(RelayBotService::class)->handlePrivateMessage($this->privateMessage('500'));

        $this->assertDatabaseCount('intake_relay_threads', 1);
    }

    // ---- 8. a mapping in a chat that is no longer a destination -------------

    /**
     * An old mapping pointing at a group this sender no longer routes to is
     * simply not used.
     *
     * The destination list is rebuilt from the sender's current classification
     * every time, so a stale row cannot resurrect a retired group. It is left in
     * place rather than rewritten: repairing history is an admin decision, not
     * something a message handler should do on the fly.
     */
    public function test_a_mapping_for_a_retired_group_is_not_used(): void
    {
        $party = $this->party('تصنيف أ');
        // The Classification's Intake Group, where this conversation was
        // relayed from 2026-10-16 to 2026-10-22.
        $this->requestGroupFor($party, '-100888');
        $this->operatorFor($party, '-100111', '9007');
        $this->sender($party, '500');

        // Left over from when this sender routed somewhere else.
        IntakeRelayThread::create(['telegram_chat_id' => '-100888', 'telegram_user_id' => '500', 'topic_id' => 7]);

        $tg = Mockery::mock(IntakeTelegramClient::class);
        $tg->shouldReceive('createForumTopicDetailed')->once()->with('-100111', Mockery::any())->andReturn(ForumTopicResult::created(42));
        $tg->shouldReceive('copyMessageDetailed')->once()->with('-100111', '500', 10, 42)->andReturn(TelegramSendResult::success());
        // The retired group is never contacted.
        $tg->shouldNotReceive('copyMessageDetailed')->with('-100888', Mockery::any(), Mockery::any(), Mockery::any());
        $this->app->instance(IntakeTelegramClient::class, $tg);

        $this->app->make(RelayBotService::class)->handlePrivateMessage($this->privateMessage('500'));

        $this->assertDatabaseHas('intake_relay_threads', ['telegram_chat_id' => '-100888', 'topic_id' => 7]);
        $this->assertDatabaseHas('intake_relay_threads', ['telegram_chat_id' => '-100111', 'topic_id' => 42]);
    }

    // ---- 18. observability --------------------------------------------------

    /**
     * A skipped relay is loud in the log and silent on Telegram.
     *
     * The reason code is the point: "this classification has no group" is an
     * administrative task, and it must not look like the bot being down.
     * The message body never appears.
     */
    public function test_a_skipped_relay_logs_a_reason_code_without_the_message(): void
    {
        $party = $this->party('تصنيف جديد');
        $sender = $this->sender($party, '500');

        Log::shouldReceive('info')->zeroOrMoreTimes();
        Log::shouldReceive('warning')
            ->once()
            ->with('intake.relay.destination_missing', Mockery::on(function (array $context) use ($sender): bool {
                $this->assertSame('destination_group_missing', $context['reason']);
                $this->assertSame($sender->id, $context['sender_id']);
                $this->assertSame('500', $context['telegram_user_id']);
                $this->assertArrayNotHasKey('text', $context);
                $this->assertArrayNotHasKey('message', $context);

                return true;
            }));

        $tg = Mockery::mock(IntakeTelegramClient::class);
        $tg->shouldNotReceive('createForumTopicDetailed');
        $this->app->instance(IntakeTelegramClient::class, $tg);

        $this->app->make(RelayBotService::class)->handlePrivateMessage($this->privateMessage('500', 'رقم حسابي السري 1234'));
    }
}
