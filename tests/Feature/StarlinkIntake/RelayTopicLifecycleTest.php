<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakeParty;
use App\Modules\StarlinkIntake\Models\IntakeRelayThread;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Modules\StarlinkIntake\Services\Telegram\ForumTopicResult;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeTelegramClient;
use App\Modules\StarlinkIntake\Services\Telegram\RelayBotService;
use App\Modules\StarlinkIntake\Services\Telegram\TelegramSendResult;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Tests\Feature\Concerns\ResolvesClassificationForParty;
use Tests\TestCase;

/**
 * How many forum topics one conversation is allowed to have, and when a new one
 * is legitimate.
 *
 * ## The defect
 *
 * A copy that failed for ANY reason created a replacement topic and overwrote
 * the mapping. Telegram's transport is not perfectly reliable, so a dropped
 * connection produced a second topic, and the one before it became invisible to
 * the database — the operator kept replying in a thread nothing mapped, which
 * is what `intake.relay.thread_not_found` records. Enough failures, enough
 * topics: the reported case had three.
 *
 * ## The rule
 *
 * One active topic per (destination group, sender). A replacement is created
 * only when Telegram says the topic itself is gone, only in the SAME group, and
 * only once per discovery.
 */
final class RelayTopicLifecycleTest extends TestCase
{
    use MockeryPHPUnitIntegration;
    use RefreshDatabase;
    use ResolvesClassificationForParty;

    private const CHAT = '-100111';

    /** @return array<string,mixed> */
    private function privateMessage(string $userId, int $messageId = 10): array
    {
        return [
            'message_id' => $messageId,
            'chat' => ['id' => $userId, 'type' => 'private'],
            'from' => ['id' => $userId, 'is_bot' => false, 'first_name' => 'Ali', 'username' => 'ali_user'],
            'text' => 'مرحبا',
        ];
    }

    private function configuredSender(string $telegramId = '500'): void
    {
        $party = IntakeParty::create(['name' => 'تصنيف أ', 'is_active' => true]);
        $user = User::factory()->create();
        $operator = IntakeOperator::create([
            'user_id' => $user->id,
            'telegram_id' => '9100',
            'is_active' => true,
        ]);
        $this->assignOperators($party, (int) $operator->id);
        // The conversation goes to the Classification's group.
        $this->conversationGroupFor($party, self::CHAT);

        IntakeSender::create([
            'telegram_id' => $telegramId,
            'label' => 'Sender A',
            'is_active' => true,
            'party_id' => $party->id,
            'classification_id' => $this->classificationFor($party),
        ]);
    }

    private function relay(): RelayBotService
    {
        return $this->app->make(RelayBotService::class);
    }

    /** Telegram's own wording for a forum topic that no longer exists. */
    private function threadGone(): TelegramSendResult
    {
        return TelegramSendResult::failure('400', 'Bad Request: message thread not found');
    }

    // ---- 12. a transient failure must not mint a topic ---------------------

    /**
     * THE regression. A dropped connection is not a deleted topic.
     *
     * `copyMessage` returned false for both, so the relay could not tell them
     * apart and treated every failure as "the topic is gone". This asserts the
     * distinction directly: an uncertain transport leaves the mapping exactly
     * as it was and creates nothing.
     */
    public function test_a_transport_failure_does_not_create_a_second_topic(): void
    {
        $this->configuredSender();
        IntakeRelayThread::create(['telegram_chat_id' => self::CHAT, 'telegram_user_id' => '500', 'topic_id' => 41]);

        $tg = Mockery::mock(IntakeTelegramClient::class);
        $tg->shouldReceive('copyMessageDetailed')->once()
            ->with(self::CHAT, '500', 10, 41)
            ->andReturn(TelegramSendResult::uncertain());
        $tg->shouldNotReceive('createForumTopicDetailed');
        $this->app->instance(IntakeTelegramClient::class, $tg);

        $this->relay()->handlePrivateMessage($this->privateMessage('500'));

        $this->assertDatabaseHas('intake_relay_threads', ['telegram_user_id' => '500', 'topic_id' => 41]);
        $this->assertDatabaseCount('intake_relay_threads', 1);
    }

    /** Nor does an ordinary Telegram refusal that is not about the topic. */
    public function test_a_permission_error_does_not_create_a_second_topic(): void
    {
        $this->configuredSender();
        IntakeRelayThread::create(['telegram_chat_id' => self::CHAT, 'telegram_user_id' => '500', 'topic_id' => 41]);

        $tg = Mockery::mock(IntakeTelegramClient::class);
        $tg->shouldReceive('copyMessageDetailed')->once()
            ->andReturn(TelegramSendResult::failure('403', 'Forbidden: bot is not a member of the supergroup chat'));
        $tg->shouldNotReceive('createForumTopicDetailed');
        $this->app->instance(IntakeTelegramClient::class, $tg);

        $this->relay()->handlePrivateMessage($this->privateMessage('500'));

        $this->assertDatabaseHas('intake_relay_threads', ['telegram_user_id' => '500', 'topic_id' => 41]);
        $this->assertDatabaseCount('intake_relay_threads', 1);
    }

    /**
     * Three retries of a failing send still leave one topic.
     *
     * The shape of the production incident: repeated transient failures on the
     * same conversation. Before, that was three topics.
     */
    public function test_repeated_transport_failures_leave_exactly_one_topic(): void
    {
        $this->configuredSender();
        IntakeRelayThread::create(['telegram_chat_id' => self::CHAT, 'telegram_user_id' => '500', 'topic_id' => 41]);

        $tg = Mockery::mock(IntakeTelegramClient::class);
        $tg->shouldReceive('copyMessageDetailed')->times(3)->andReturn(TelegramSendResult::uncertain());
        $tg->shouldNotReceive('createForumTopicDetailed');
        $this->app->instance(IntakeTelegramClient::class, $tg);

        foreach ([10, 11, 12] as $messageId) {
            $this->relay()->handlePrivateMessage($this->privateMessage('500', $messageId));
        }

        $this->assertDatabaseCount('intake_relay_threads', 1);
        $this->assertDatabaseHas('intake_relay_threads', ['topic_id' => 41]);
    }

    // ---- 9. a genuinely deleted topic IS replaced, in the same group --------

    public function test_a_deleted_topic_is_replaced_once_in_the_same_group(): void
    {
        $this->configuredSender();
        IntakeRelayThread::create(['telegram_chat_id' => self::CHAT, 'telegram_user_id' => '500', 'topic_id' => 41]);

        $tg = Mockery::mock(IntakeTelegramClient::class);
        $tg->shouldReceive('copyMessageDetailed')->once()->with(self::CHAT, '500', 10, 41)->andReturn($this->threadGone());
        // Same group. Never re-derived, never another one.
        $tg->shouldReceive('createForumTopicDetailed')->once()->with(self::CHAT, Mockery::any())->andReturn(ForumTopicResult::created(42));
        $tg->shouldReceive('copyMessageDetailed')->once()->with(self::CHAT, '500', 10, 42)->andReturn(TelegramSendResult::success());
        $this->app->instance(IntakeTelegramClient::class, $tg);

        $this->relay()->handlePrivateMessage($this->privateMessage('500'));

        $this->assertDatabaseCount('intake_relay_threads', 1);
        $this->assertDatabaseHas('intake_relay_threads', ['telegram_chat_id' => self::CHAT, 'topic_id' => 42]);
    }

    /**
     * A replacement Telegram DEFINITELY refused leaves no mapping at all.
     *
     * Both facts are known here: the old topic is gone (Telegram said so) and
     * the new one was never created (Telegram said so again). A row pointing at
     * neither would be a mapping to nothing, so it goes, and the next message
     * starts cleanly. This asserted a surviving placeholder; that only made
     * sense while a definite failure and an uncertain one were the same value.
     */
    public function test_a_definitely_failed_replacement_leaves_no_mapping(): void
    {
        $this->configuredSender();
        IntakeRelayThread::create(['telegram_chat_id' => self::CHAT, 'telegram_user_id' => '500', 'topic_id' => 41]);

        $tg = Mockery::mock(IntakeTelegramClient::class);
        $tg->shouldReceive('copyMessageDetailed')->once()->andReturn($this->threadGone());
        $tg->shouldReceive('createForumTopicDetailed')->once()->andReturn(ForumTopicResult::failure('400', 'Bad Request: chat not found'));
        $this->app->instance(IntakeTelegramClient::class, $tg);

        $this->relay()->handlePrivateMessage($this->privateMessage('500'));

        // Nothing is left pretending to be deliverable.
        $this->assertDatabaseCount('intake_relay_threads', 0);
    }

    // ---- 3 & 10. concurrency ------------------------------------------------

    /**
     * Two messages from one sender arriving together produce ONE topic.
     *
     * Deterministic rather than threaded: the second delivery is invoked from
     * inside `createForumTopic`, which is exactly the window a real race lives
     * in — the first worker has claimed the mapping row and is waiting on
     * Telegram. The claim is a unique-index insert, so the second worker cannot
     * claim it too; it finds a placeholder that is still in flight and skips.
     */
    public function test_two_simultaneous_messages_create_one_topic(): void
    {
        $this->configuredSender();

        $tg = Mockery::mock(IntakeTelegramClient::class);
        $tg->shouldReceive('createForumTopicDetailed')->once()->with(self::CHAT, Mockery::any())
            ->andReturnUsing(function () {
                // The second update lands while the first is still creating.
                $this->relay()->handlePrivateMessage($this->privateMessage('500', 11));

                return ForumTopicResult::created(42);
            });
        $tg->shouldReceive('copyMessageDetailed')->once()->with(self::CHAT, '500', 10, 42)->andReturn(TelegramSendResult::success());
        $this->app->instance(IntakeTelegramClient::class, $tg);

        $this->relay()->handlePrivateMessage($this->privateMessage('500', 10));

        $this->assertDatabaseCount('intake_relay_threads', 1);
        $this->assertDatabaseHas('intake_relay_threads', ['telegram_user_id' => '500', 'topic_id' => 42]);
    }

    /**
     * Two workers discovering the same DELETED topic produce one replacement.
     *
     * The claim here is a compare-and-swap on the topic id, so only the worker
     * that moves it off the stale value may create. The loser skips this
     * message rather than adding a topic nobody asked for.
     */
    public function test_two_workers_replacing_the_same_dead_topic_create_one(): void
    {
        $this->configuredSender();
        IntakeRelayThread::create(['telegram_chat_id' => self::CHAT, 'telegram_user_id' => '500', 'topic_id' => 41]);

        /*
         * The second worker is released from inside the FIRST failed copy —
         * before the first has claimed anything.
         *
         * That is the window the compare-and-swap exists for, and putting the
         * re-entry any later would not test it: once the claim is written, the
         * in-flight grace period alone turns the second worker away, and the
         * swap could be deleted with every test still green.
         *
         * So both workers read `topic_id = 41`, both are told the topic is
         * gone, and both try to replace it. Only the one that moves the row off
         * 41 may create.
         */
        $reentered = false;

        $tg = Mockery::mock(IntakeTelegramClient::class);
        $tg->shouldReceive('copyMessageDetailed')->with(self::CHAT, '500', 10, 41)
            ->andReturnUsing(function () use (&$reentered) {
                if (! $reentered) {
                    $reentered = true;
                    $this->relay()->handlePrivateMessage($this->privateMessage('500', 10));
                }

                return $this->threadGone();
            });
        $tg->shouldReceive('createForumTopicDetailed')->once()->with(self::CHAT, Mockery::any())->andReturn(ForumTopicResult::created(42));
        $tg->shouldReceive('copyMessageDetailed')->with(self::CHAT, '500', 10, 42)->andReturn(TelegramSendResult::success());
        $this->app->instance(IntakeTelegramClient::class, $tg);

        $this->relay()->handlePrivateMessage($this->privateMessage('500', 10));

        $this->assertDatabaseCount('intake_relay_threads', 1);
        $this->assertDatabaseHas('intake_relay_threads', ['topic_id' => 42]);
    }

    // ---- 11. an abandoned claim recovers -----------------------------------

    /**
     * An old placeholder is NOT reclaimed, however old it is.
     *
     * This asserted the opposite, and the reasoning was wrong. A placeholder
     * outlives its create for two reasons — the worker died, or the connection
     * dropped — and in BOTH the same question is unanswerable: did Telegram
     * create the topic before we lost contact? Age cannot answer it. A timeout
     * says how long ago the call was, never what Telegram did with it.
     *
     * Recreating on that guess is exactly how one sender ends up with several
     * topics. So the conversation is contained rather than repaired: it stays
     * inert, the audit reports it as `placeholder_topic`, and an administrator
     * resolves it. A blocked conversation somebody can see beats a duplicated
     * one nobody can.
     */
    public function test_an_old_placeholder_is_never_reclaimed_automatically(): void
    {
        $this->configuredSender();
        $thread = IntakeRelayThread::create(['telegram_chat_id' => self::CHAT, 'telegram_user_id' => '500', 'topic_id' => 0]);
        $thread->forceFill(['updated_at' => now()->subDays(3)])->save();

        $tg = Mockery::mock(IntakeTelegramClient::class);
        $tg->shouldNotReceive('createForumTopicDetailed');
        $tg->shouldNotReceive('copyMessageDetailed');
        $this->app->instance(IntakeTelegramClient::class, $tg);

        $this->relay()->handlePrivateMessage($this->privateMessage('500'));

        $this->assertDatabaseCount('intake_relay_threads', 1);
        $this->assertDatabaseHas('intake_relay_threads', ['telegram_user_id' => '500', 'topic_id' => 0]);
    }

    // ---- A. a DEFINITE create failure leaves nothing behind ----------------

    /**
     * Telegram refused, so it certainly did not create a topic. The claim is
     * released and a later message may try again.
     *
     * The contrast with the uncertain case below is the whole point: this is
     * safe to retry precisely because the outcome is known.
     */
    public function test_a_definite_create_failure_releases_the_claim(): void
    {
        $this->configuredSender();

        $tg = Mockery::mock(IntakeTelegramClient::class);
        $tg->shouldReceive('createForumTopicDetailed')->once()->with(self::CHAT, Mockery::any())
            ->andReturn(ForumTopicResult::failure('400', 'Bad Request: chat not found'));
        $tg->shouldNotReceive('copyMessageDetailed');
        $this->app->instance(IntakeTelegramClient::class, $tg);

        $this->relay()->handlePrivateMessage($this->privateMessage('500'));

        $this->assertDatabaseCount('intake_relay_threads', 0);
    }

    /** And a later message retries, once, because the failure was definite. */
    public function test_a_definite_failure_may_be_retried_by_a_later_message(): void
    {
        $this->configuredSender();

        $tg = Mockery::mock(IntakeTelegramClient::class);
        $tg->shouldReceive('createForumTopicDetailed')->once()->ordered()
            ->andReturn(ForumTopicResult::failure('400', 'Bad Request: chat not found'));
        $tg->shouldReceive('createForumTopicDetailed')->once()->ordered()
            ->andReturn(ForumTopicResult::created(42));
        $tg->shouldReceive('copyMessageDetailed')->once()->with(self::CHAT, '500', 11, 42)
            ->andReturn(TelegramSendResult::success());
        $this->app->instance(IntakeTelegramClient::class, $tg);

        $this->relay()->handlePrivateMessage($this->privateMessage('500', 10));
        $this->relay()->handlePrivateMessage($this->privateMessage('500', 11));

        $this->assertDatabaseCount('intake_relay_threads', 1);
        $this->assertDatabaseHas('intake_relay_threads', ['topic_id' => 42]);
    }

    // ---- B & C. an UNCERTAIN create outcome fails closed -------------------

    /**
     * The connection dropped during `createForumTopic`. Telegram may or may not
     * have created the topic, and there is no way to ask.
     *
     * Nothing is created and nothing is released: the claim stays as an inert
     * placeholder and the outcome is logged for manual repair. Releasing it
     * would let the next message create a second topic beside one that may
     * already exist — the production symptom exactly.
     */
    public function test_an_uncertain_create_leaves_the_claim_and_creates_nothing(): void
    {
        $this->configuredSender();

        Log::shouldReceive('info')->zeroOrMoreTimes();
        Log::shouldReceive('warning')
            ->once()
            ->with('intake.relay.topic_create_outcome_uncertain', Mockery::on(function (array $context): bool {
                $this->assertSame('500', $context['telegram_user_id']);
                $this->assertSame(self::CHAT, $context['telegram_chat_id']);
                $this->assertSame('topic_create_outcome_uncertain', $context['reason']);

                return true;
            }));

        $tg = Mockery::mock(IntakeTelegramClient::class);
        $tg->shouldReceive('createForumTopicDetailed')->once()->andReturn(ForumTopicResult::uncertain());
        $tg->shouldNotReceive('copyMessageDetailed');
        $this->app->instance(IntakeTelegramClient::class, $tg);

        $this->relay()->handlePrivateMessage($this->privateMessage('500'));

        $this->assertDatabaseHas('intake_relay_threads', [
            'telegram_chat_id' => self::CHAT,
            'telegram_user_id' => '500',
            'topic_id' => 0,
        ]);
    }

    /**
     * C. Later messages do not quietly resolve the uncertainty either.
     *
     * Two more arrive, one long after any plausible in-flight window. Neither
     * creates a topic. This is the assertion that a timer cannot be
     * reintroduced as the answer.
     */
    public function test_later_messages_never_resolve_an_uncertain_create(): void
    {
        $this->configuredSender();

        $tg = Mockery::mock(IntakeTelegramClient::class);
        $tg->shouldReceive('createForumTopicDetailed')->once()->andReturn(ForumTopicResult::uncertain());
        $this->app->instance(IntakeTelegramClient::class, $tg);

        $this->relay()->handlePrivateMessage($this->privateMessage('500', 10));

        IntakeRelayThread::query()->update(['updated_at' => now()->subDays(2)]);

        $this->relay()->handlePrivateMessage($this->privateMessage('500', 11));
        $this->relay()->handlePrivateMessage($this->privateMessage('500', 12));

        $this->assertDatabaseCount('intake_relay_threads', 1);
        $this->assertDatabaseHas('intake_relay_threads', ['topic_id' => 0]);
    }

    /** The audit surfaces it, so containment is not the same as losing it. */
    public function test_an_uncertain_claim_is_reported_by_the_audit(): void
    {
        $this->configuredSender();

        $tg = Mockery::mock(IntakeTelegramClient::class);
        $tg->shouldReceive('createForumTopicDetailed')->once()->andReturn(ForumTopicResult::uncertain());
        $this->app->instance(IntakeTelegramClient::class, $tg);

        $this->relay()->handlePrivateMessage($this->privateMessage('500'));

        Artisan::call('intake:report-relay-destinations', ['--json' => true]);
        $report = json_decode(Artisan::output(), true);

        $this->assertSame('placeholder_topic', $report['suspicious'][0]['reason']);
    }

    /** A fresh placeholder is another worker's in-flight create, and is left alone. */
    public function test_a_fresh_placeholder_is_left_to_its_owner(): void
    {
        $this->configuredSender();
        IntakeRelayThread::create(['telegram_chat_id' => self::CHAT, 'telegram_user_id' => '500', 'topic_id' => 0]);

        $tg = Mockery::mock(IntakeTelegramClient::class);
        $tg->shouldNotReceive('createForumTopicDetailed');
        $tg->shouldNotReceive('copyMessageDetailed');
        $this->app->instance(IntakeTelegramClient::class, $tg);

        $this->relay()->handlePrivateMessage($this->privateMessage('500'));

        $this->assertDatabaseCount('intake_relay_threads', 1);
        $this->assertDatabaseHas('intake_relay_threads', ['topic_id' => 0]);
    }

    // ---- 16. the database backs the invariant ------------------------------

    /**
     * One mapping per (group, sender), enforced by the schema.
     *
     * The application locking above is the first line; this is why a bug in it
     * cannot produce two rows. It also explains the production symptom: the
     * duplicates were never rows, they were Telegram topics the database had
     * stopped pointing at.
     */
    public function test_the_schema_refuses_a_second_mapping_for_one_group_and_sender(): void
    {
        IntakeRelayThread::create(['telegram_chat_id' => self::CHAT, 'telegram_user_id' => '500', 'topic_id' => 41]);

        $this->expectExceptionMessageMatches('/UNIQUE|Integrity constraint/i');
        IntakeRelayThread::create(['telegram_chat_id' => self::CHAT, 'telegram_user_id' => '500', 'topic_id' => 42]);
    }
}
