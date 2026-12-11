<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakeParty;
use App\Modules\StarlinkIntake\Models\IntakeRelayThread;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeTelegramClient;
use App\Modules\StarlinkIntake\Services\Telegram\RelayBotService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Tests\Feature\Concerns\ResolvesClassificationForParty;
use Tests\TestCase;

/**
 * A stored mapping is not authority to reply.
 *
 * ## The half that was still open
 *
 * The inbound direction was fixed first: a sender with no current destination
 * is no longer relayed into somebody else's group. But the mappings written
 * while the fallback existed are still in `intake_relay_threads`, and they are
 * deliberately not deleted — they are the audit trail for repairing this.
 *
 * The reverse direction read those rows as sufficient: find
 * `(telegram_chat_id, topic_id)`, take `telegram_user_id`, send. So an operator
 * sitting in a group that is no longer — or never was — a destination for that
 * customer could keep replying to them, and the customer could keep answering.
 * Half the cross-operator routing problem survived the inbound fix.
 *
 * ## The rule
 *
 * Before a group message is forwarded to a private customer, the mapping's
 * `telegram_chat_id` must still be one of that sender's CURRENT destinations —
 * the relay group of an eligible Operator still serving their current
 * Classification (restored 2026-10-22; from 2026-10-16 until then it was the
 * Classification's Intake Group) — re-derived live and never read off the row.
 * Otherwise the reply is dropped, and never rerouted to another Operator.
 *
 * The historical topic stays visible in Telegram and the row stays in the
 * database. It is simply inert for live communication.
 */
final class RelayReplyAuthorizationTest extends TestCase
{
    use MockeryPHPUnitIntegration;
    use RefreshDatabase;
    use ResolvesClassificationForParty;

    private const GROUP_A = '-100111';

    private const GROUP_B = '-100222';

    private function party(string $name): IntakeParty
    {
        return IntakeParty::create(['name' => $name, 'is_active' => true]);
    }

    /**
     * An Operator of the party's Classification relaying its conversations
     * into this chat — the destination a reply must come from (restored
     * 2026-10-22).
     */
    private function operatorFor(IntakeParty $party, ?string $relayChatId, string $telegramId): IntakeOperator
    {
        $operator = IntakeOperator::create([
            'user_id' => User::factory()->create()->id,
            'telegram_id' => $telegramId,
            'relay_chat_id' => $relayChatId,
            'relay_enabled' => true,
            'is_active' => true,
        ]);
        $this->assignOperators($party, (int) $operator->id);

        return $operator;
    }

    private function sender(IntakeParty $party, string $telegramId = '500'): IntakeSender
    {
        return IntakeSender::create([
            'telegram_id' => $telegramId,
            'label' => 'Sender A',
            'is_active' => true,
            'party_id' => $party->id,
            'classification_id' => $this->classificationFor($party),
        ]);
    }

    /** @return array<string,mixed> */
    private function groupReply(string $chatId, int $topicId, string $text = 'رد المشغل'): array
    {
        return [
            'message_id' => 1,
            'chat' => ['id' => $chatId, 'type' => 'supergroup'],
            'from' => ['id' => '7001', 'is_bot' => false],
            'message_thread_id' => $topicId,
            'text' => $text,
        ];
    }

    // ---- 1 & 8. the current path is unchanged ------------------------------

    public function test_a_reply_from_the_current_destination_is_forwarded(): void
    {
        $party = $this->party('تصنيف أ');
        $this->operatorFor($party, self::GROUP_A, '9001');
        $this->sender($party);
        IntakeRelayThread::create(['telegram_chat_id' => self::GROUP_A, 'telegram_user_id' => '500', 'topic_id' => 42]);

        $tg = Mockery::mock(IntakeTelegramClient::class);
        $tg->shouldReceive('sendMessage')->once()->with('500', 'رد المشغل')->andReturnTrue();
        $this->app->instance(IntakeTelegramClient::class, $tg);

        $this->app->make(RelayBotService::class)->handleRelayGroupMessage($this->groupReply(self::GROUP_A, 42));
    }

    // ---- 2 & 5. a historical wrong-group mapping is inert -------------------

    /**
     * THE blocker. The mapping exists, the topic exists, the operator typed —
     * and the customer must not hear from them.
     *
     * Group B is a real, configured, active relay group. It is simply not one
     * of THIS sender's destinations, and a row saying otherwise is exactly the
     * corruption this workstream exists to contain.
     */
    public function test_a_reply_from_a_group_that_is_not_a_current_destination_is_dropped(): void
    {
        $partyA = $this->party('تصنيف أ');
        $this->operatorFor($partyA, self::GROUP_A, '9001');
        $sender = $this->sender($partyA);

        // Another operator's group, valid in its own right.
        $partyB = $this->party('تصنيف ب');
        $this->operatorFor($partyB, self::GROUP_B, '9002');

        // Written while the environment fallback existed.
        IntakeRelayThread::create(['telegram_chat_id' => self::GROUP_B, 'telegram_user_id' => '500', 'topic_id' => 77]);

        Log::shouldReceive('info')->zeroOrMoreTimes();
        Log::shouldReceive('warning')
            ->once()
            ->with('intake.relay.stale_destination_reply_blocked', Mockery::on(function (array $context) use ($sender): bool {
                $this->assertSame(self::GROUP_B, $context['telegram_chat_id']);
                $this->assertSame(77, $context['topic_id']);
                $this->assertSame('500', $context['telegram_user_id']);
                $this->assertSame($sender->id, $context['sender_id']);
                $this->assertSame('destination_no_longer_authorized', $context['reason']);
                // 7. never the operator's words.
                $this->assertArrayNotHasKey('text', $context);
                $this->assertArrayNotHasKey('message', $context);

                return true;
            }));

        $tg = Mockery::mock(IntakeTelegramClient::class);
        $tg->shouldNotReceive('sendMessage');
        $this->app->instance(IntakeTelegramClient::class, $tg);

        $this->app->make(RelayBotService::class)->handleRelayGroupMessage(
            $this->groupReply(self::GROUP_B, 77, 'رد سري من مجموعة أخرى'),
        );

        // The row survives: it is the audit trail for repairing this.
        $this->assertDatabaseHas('intake_relay_threads', ['telegram_chat_id' => self::GROUP_B, 'topic_id' => 77]);
    }

    // ---- 3. the sender has no destination at all ---------------------------

    public function test_a_reply_is_dropped_when_the_sender_has_no_destination(): void
    {
        $party = $this->party('تصنيف جديد');
        $this->sender($party);
        IntakeRelayThread::create(['telegram_chat_id' => self::GROUP_A, 'telegram_user_id' => '500', 'topic_id' => 42]);

        $tg = Mockery::mock(IntakeTelegramClient::class);
        $tg->shouldNotReceive('sendMessage');
        $this->app->instance(IntakeTelegramClient::class, $tg);

        $this->app->make(RelayBotService::class)->handleRelayGroupMessage($this->groupReply(self::GROUP_A, 42));
    }

    /** An unknown or inactive sender cannot be replied to either. */
    public function test_a_reply_is_dropped_when_the_sender_is_unknown(): void
    {
        IntakeRelayThread::create(['telegram_chat_id' => self::GROUP_A, 'telegram_user_id' => '500', 'topic_id' => 42]);

        $tg = Mockery::mock(IntakeTelegramClient::class);
        $tg->shouldNotReceive('sendMessage');
        $this->app->instance(IntakeTelegramClient::class, $tg);

        $this->app->make(RelayBotService::class)->handleRelayGroupMessage($this->groupReply(self::GROUP_A, 42));
    }

    // ---- 4. the classification moved ---------------------------------------

    /**
     * The sender was moved from A to B. The old topic in A goes quiet; the
     * current one in B works.
     *
     * Both mappings exist at once, which is the realistic state after a move —
     * and the discriminator is the sender's CURRENT classification, not which
     * row is newer.
     */
    public function test_after_a_classification_move_only_the_new_group_may_reply(): void
    {
        $partyA = $this->party('تصنيف أ');
        $this->operatorFor($partyA, self::GROUP_A, '9001');
        $partyB = $this->party('تصنيف ب');
        $this->operatorFor($partyB, self::GROUP_B, '9002');

        $sender = $this->sender($partyA);
        IntakeRelayThread::create(['telegram_chat_id' => self::GROUP_A, 'telegram_user_id' => '500', 'topic_id' => 42]);

        // The move.
        $sender->forceFill(['classification_id' => $this->classificationFor($partyB)])->save();
        IntakeRelayThread::create(['telegram_chat_id' => self::GROUP_B, 'telegram_user_id' => '500', 'topic_id' => 77]);

        $tg = Mockery::mock(IntakeTelegramClient::class);
        $tg->shouldReceive('sendMessage')->once()->with('500', 'من ب')->andReturnTrue();
        $this->app->instance(IntakeTelegramClient::class, $tg);

        $svc = $this->app->make(RelayBotService::class);
        // The old group is inert.
        $svc->handleRelayGroupMessage($this->groupReply(self::GROUP_A, 42, 'من أ'));
        // The current one is not.
        $svc->handleRelayGroupMessage($this->groupReply(self::GROUP_B, 77, 'من ب'));
    }

    /**
     * The topic speaks for the customer only while LIVE authority says its
     * group is an eligible Operator's: switching the Operator's relay off
     * silences it, switching it back restores it, and revoking the Operator's
     * Classification makes it inert for good — no other group or Operator takes
     * the reply. The Classification's Intake Group decides nothing here.
     */
    public function test_the_operators_relay_switch_and_assignment_decide_whether_its_topic_speaks(): void
    {
        $party = $this->party('تصنيف أ');
        $operator = $this->operatorFor($party, self::GROUP_A, '9001');
        $this->sender($party);
        IntakeRelayThread::create(['telegram_chat_id' => self::GROUP_A, 'telegram_user_id' => '500', 'topic_id' => 42]);

        $tg = Mockery::mock(IntakeTelegramClient::class);
        // Exactly two replies reach the customer: before the switch, and after
        // it is turned back on.
        $tg->shouldReceive('sendMessage')->once()->with('500', 'قبل')->andReturnTrue();
        $tg->shouldReceive('sendMessage')->once()->with('500', 'بعد التشغيل')->andReturnTrue();
        $this->app->instance(IntakeTelegramClient::class, $tg);
        $relay = $this->app->make(RelayBotService::class);

        $relay->handleRelayGroupMessage($this->groupReply(self::GROUP_A, 42, 'قبل'));

        $operator->forceFill(['relay_enabled' => false])->save();
        $relay->handleRelayGroupMessage($this->groupReply(self::GROUP_A, 42, 'أثناء الإيقاف'));

        $operator->forceFill(['relay_enabled' => true])->save();
        $relay->handleRelayGroupMessage($this->groupReply(self::GROUP_A, 42, 'بعد التشغيل'));

        DB::table('intake_operator_party')->where('intake_operator_id', $operator->id)->delete();
        $relay->handleRelayGroupMessage($this->groupReply(self::GROUP_A, 42, 'بعد سحب التصنيف'));
    }

    /**
     * A Sender linked to a Platform User is answerable only while that person
     * holds the chat and is not disabled (2026-10-16): a reply to a disabled
     * account, or to a chat its person left, reaches nobody.
     */
    public function test_a_reply_never_reaches_a_sender_whose_person_is_gone(): void
    {
        $party = $this->party('تصنيف أ');
        $this->operatorFor($party, self::GROUP_A, '9001');
        $person = User::factory()->create(['telegram_chat_id' => '500']);
        $this->sender($party)->forceFill(['user_id' => $person->id])->save();
        IntakeRelayThread::create(['telegram_chat_id' => self::GROUP_A, 'telegram_user_id' => '500', 'topic_id' => 42]);

        $tg = Mockery::mock(IntakeTelegramClient::class);
        $tg->shouldReceive('sendMessage')->once()->with('500', 'قبل')->andReturnTrue();
        $this->app->instance(IntakeTelegramClient::class, $tg);
        $relay = $this->app->make(RelayBotService::class);

        $relay->handleRelayGroupMessage($this->groupReply(self::GROUP_A, 42, 'قبل'));

        $person->forceFill(['disabled_at' => now()])->save();
        $relay->handleRelayGroupMessage($this->groupReply(self::GROUP_A, 42, 'بعد التعطيل'));

        $person->forceFill(['disabled_at' => null, 'telegram_chat_id' => '501'])->save();
        $relay->handleRelayGroupMessage($this->groupReply(self::GROUP_A, 42, 'بعد تغيير الرقم'));
    }

    // ---- 6. the environment default is not authority -----------------------

    /**
     * A configured `relay_group_id` does not authorise a reply.
     *
     * The inbound side stopped reading it; this proves the reverse side never
     * started. The group is the environment default AND holds a real mapping,
     * and it is still not a destination for this sender.
     */
    public function test_the_environment_default_does_not_authorise_a_reply(): void
    {
        config()->set('starlink_intake.relay_group_id', self::GROUP_B);

        $partyA = $this->party('تصنيف أ');
        $this->operatorFor($partyA, self::GROUP_A, '9001');
        $this->sender($partyA);

        IntakeRelayThread::create(['telegram_chat_id' => self::GROUP_B, 'telegram_user_id' => '500', 'topic_id' => 77]);

        $tg = Mockery::mock(IntakeTelegramClient::class);
        $tg->shouldNotReceive('sendMessage');
        $this->app->instance(IntakeTelegramClient::class, $tg);

        $this->app->make(RelayBotService::class)->handleRelayGroupMessage($this->groupReply(self::GROUP_B, 77));
    }

    // ---- the three lifecycle cases stay distinct ---------------------------

    /**
     * A. no mapping at all -> `thread_not_found`, not the stale-destination
     * reason. The two mean different things and lead to different actions.
     */
    public function test_a_missing_mapping_keeps_its_own_reason_code(): void
    {
        Log::shouldReceive('info')->zeroOrMoreTimes();
        Log::shouldReceive('warning')
            ->once()
            ->with('intake.relay.thread_not_found', Mockery::on(fn (array $c): bool => $c['topic_id'] === 99
                && $c['reason'] === 'topic_mapping_conflict'));

        $tg = Mockery::mock(IntakeTelegramClient::class);
        $tg->shouldNotReceive('sendMessage');
        $this->app->instance(IntakeTelegramClient::class, $tg);

        $this->app->make(RelayBotService::class)->handleRelayGroupMessage($this->groupReply('-100999', 99));
    }
}
