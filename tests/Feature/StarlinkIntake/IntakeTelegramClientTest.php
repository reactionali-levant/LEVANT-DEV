<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\StarlinkIntake\Models\IntakeGroup;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakeRelayThread;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeTelegramClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class IntakeTelegramClientTest extends TestCase
{
    use RefreshDatabase;

    public function test_sends_message_with_thread_id_when_provided(): void
    {
        config()->set('starlink_intake.bot_token', 'TOKEN');
        Http::fake(['*' => Http::response(['ok' => true])]);

        $client = $this->app->make(IntakeTelegramClient::class);
        $ok = $client->sendMessage('-100999', 'مرحبا', 42);

        $this->assertTrue($ok);
        Http::assertSent(function ($request) {
            return str_contains($request->url(), '/botTOKEN/sendMessage')
                && $request['chat_id'] === '-100999'
                && (int) $request['message_thread_id'] === 42
                && $request['text'] === 'مرحبا'
                && ! isset($request['parse_mode']);
        });
    }

    public function test_general_message_omits_thread_id_entirely(): void
    {
        config()->set('starlink_intake.bot_token', 'TOKEN');
        Http::fake(['*' => Http::response(['ok' => true, 'result' => ['message_id' => 10]])]);

        $result = $this->app->make(IntakeTelegramClient::class)
            ->sendMessageDetailed('-100999', 'إلى العام', null);

        $this->assertTrue($result->ok);
        Http::assertSent(fn ($request) => str_contains($request->url(), '/botTOKEN/sendMessage')
            && $request['chat_id'] === '-100999'
            && ! array_key_exists('message_thread_id', $request->data()));
    }

    public function test_invalid_thread_ids_fail_before_any_http_request(): void
    {
        config()->set('starlink_intake.bot_token', 'TOKEN');
        Http::fake();
        $client = $this->app->make(IntakeTelegramClient::class);

        foreach ([0, -1] as $topic) {
            $result = $client->sendMessageDetailed('-100999', 'x', $topic);
            $this->assertFalse($result->ok);
            $this->assertSame('invalid_thread_id', $result->errorCode);
            $this->assertFalse($client->sendMessage('-100999', 'x', $topic));
            $this->assertFalse($client->copyMessage('-100999', '500', 10, $topic));
        }
        Http::assertNothingSent();
    }

    public function test_create_forum_topic_returns_message_thread_id(): void
    {
        config()->set('starlink_intake.bot_token', 'TOKEN');
        Http::fake(['*' => Http::response(['ok' => true, 'result' => ['message_thread_id' => 77]])]);

        $client = $this->app->make(IntakeTelegramClient::class);
        $topicId = $client->createForumTopic('-100999', 'دعم');

        $this->assertSame(77, $topicId);
        Http::assertSent(function ($request) {
            return str_contains($request->url(), '/botTOKEN/createForumTopic')
                && $request['chat_id'] === '-100999'
                && $request['name'] === 'دعم';
        });
    }

    public function test_removes_inline_buttons_without_editing_message_text(): void
    {
        config()->set('starlink_intake.bot_token', 'TOKEN');
        Http::fake(['*' => Http::response(['ok' => true, 'result' => ['message_id' => 91]])]);

        $result = $this->app->make(IntakeTelegramClient::class)->editMessageReplyMarkupDetailed('-100999', 91);

        $this->assertTrue($result->ok);
        Http::assertSent(fn ($request) => str_contains($request->url(), '/botTOKEN/editMessageReplyMarkup')
            && $request['chat_id'] === '-100999'
            && (int) $request['message_id'] === 91
            && ! isset($request['text'])
            && json_decode($request['reply_markup'], true) === ['inline_keyboard' => []]);
    }

    public function test_copy_message_sends_thread_id_when_provided(): void
    {
        config()->set('starlink_intake.bot_token', 'TOKEN');
        Http::fake(['*' => Http::response(['ok' => true])]);

        $client = $this->app->make(IntakeTelegramClient::class);
        $ok = $client->copyMessage('-100999', '500', 10, 77);

        $this->assertTrue($ok);
        Http::assertSent(function ($request) {
            return str_contains($request->url(), '/botTOKEN/copyMessage')
                && $request['chat_id'] === '-100999'
                && $request['from_chat_id'] === '500'
                && (int) $request['message_id'] === 10
                && (int) $request['message_thread_id'] === 77;
        });
    }

    public function test_copy_message_to_general_omits_thread_id_entirely(): void
    {
        config()->set('starlink_intake.bot_token', 'TOKEN');
        Http::fake(['*' => Http::response(['ok' => true])]);

        $this->assertTrue($this->app->make(IntakeTelegramClient::class)
            ->copyMessage('-100999', '500', 10, null));
        Http::assertSent(fn ($request) => str_contains($request->url(), '/botTOKEN/copyMessage')
            && ! array_key_exists('message_thread_id', $request->data()));
    }

    /**
     * The mirror sends to the group the mapping names — when that group is the
     * Sender's destination now, their Classification's.
     *
     * The row used to be allowed to carry no chat id and fall back to
     * `relay_group_id`, which put one person's conversation wherever
     * configuration pointed. A mapping now names its own destination — see
     * `test_a_mirror_row_without_a_group_is_skipped` — and a mapping in a
     * group the Sender no longer routes to is not written to either
     * (`test_a_mapping_outside_the_current_group_is_not_mirrored`).
     */
    public function test_customer_send_can_mirror_to_existing_relay_topic(): void
    {
        config()->set('starlink_intake.bot_token', 'TOKEN');
        config()->set('starlink_intake.relay_group_id', '-100777');
        $this->senderRoutedTo('500', '-100777');
        IntakeRelayThread::create(['telegram_chat_id' => '-100777', 'telegram_user_id' => '500', 'topic_id' => 42]);
        Http::fake(['*' => Http::response(['ok' => true])]);

        $client = $this->app->make(IntakeTelegramClient::class);
        $ok = $client->sendMessage('500', 'رد البوت', mirrorToRelay: true);

        $this->assertTrue($ok);
        Http::assertSentCount(2);
        Http::assertSent(function ($request) {
            return str_contains($request->url(), '/botTOKEN/sendMessage')
                && $request['chat_id'] === '-100777'
                && (int) $request['message_thread_id'] === 42
                && $request['text'] === 'رد البوت';
        });
    }

    /**
     * A mapping with no group of its own is skipped, not sent to the
     * environment default.
     *
     * The outbound half of the wrong-group incident. `telegram_chat_id` is
     * nullable, and a row without one used to be mirrored to
     * `relay_group_id` — so a conversation with no destination acquired one
     * from configuration. It now goes nowhere, with a reason in the log.
     */
    public function test_a_mirror_row_without_a_group_is_skipped(): void
    {
        config()->set('starlink_intake.bot_token', 'TOKEN');
        config()->set('starlink_intake.relay_group_id', '-100777');
        IntakeRelayThread::create(['telegram_chat_id' => null, 'telegram_user_id' => '500', 'topic_id' => 42]);
        Http::fake(['*' => Http::response(['ok' => true])]);

        $this->app->make(IntakeTelegramClient::class)->sendMessage('500', 'رد البوت', mirrorToRelay: true);

        // Exactly one call: the reply to the customer. Nothing to any group.
        Http::assertSentCount(1);
        Http::assertNotSent(fn ($request) => (string) ($request['chat_id'] ?? '') === '-100777');
    }

    /**
     * A topic left in a group that is no longer one of the Sender's relay
     * destinations — here the Classification's Intake Group, where
     * conversations went from 2026-10-16 to 2026-10-22 — records where a
     * conversation WAS. Mirroring once wrote to every stored mapping; it
     * writes only to the current Operators' groups.
     */
    public function test_a_mapping_outside_the_current_group_is_not_mirrored(): void
    {
        config()->set('starlink_intake.bot_token', 'TOKEN');
        $this->senderRoutedTo('500', '-100777', intakeChatId: '-100888');
        IntakeRelayThread::create(['telegram_chat_id' => '-100777', 'telegram_user_id' => '500', 'topic_id' => 42]);
        IntakeRelayThread::create(['telegram_chat_id' => '-100888', 'telegram_user_id' => '500', 'topic_id' => 7]);
        Http::fake(['*' => Http::response(['ok' => true])]);

        $this->app->make(IntakeTelegramClient::class)->sendMessage('500', 'رد البوت', mirrorToRelay: true);

        Http::assertSentCount(2);
        Http::assertNotSent(fn ($request) => (string) ($request['chat_id'] ?? '') === '-100888');
    }

    public function test_default_send_does_not_mirror_operator_messages(): void
    {
        config()->set('starlink_intake.bot_token', 'TOKEN');
        config()->set('starlink_intake.relay_group_id', '-100777');
        IntakeRelayThread::create(['telegram_user_id' => '700', 'topic_id' => 99]);
        Http::fake(['*' => Http::response(['ok' => true])]);

        $client = $this->app->make(IntakeTelegramClient::class);
        $ok = $client->sendMessage('700', 'رسالة للمشغل');

        $this->assertTrue($ok);
        Http::assertSentCount(1);
    }

    /**
     * A dropped connection during topic creation is UNCERTAIN, not a failure.
     *
     * The distinction is made here and nowhere else, so it has to be tested
     * here: the relay branches on it to decide whether it may ever create
     * another topic, and if this method reported a definite failure the relay
     * would faithfully do the wrong thing. Telegram may have created the topic
     * and simply never got the answer back to us.
     */
    public function test_a_dropped_connection_during_topic_creation_is_uncertain(): void
    {
        config()->set('starlink_intake.bot_token', 'TOKEN');
        Http::fake(fn () => throw new ConnectionException('cURL error 28: timed out'));

        $result = $this->app->make(IntakeTelegramClient::class)->createForumTopicDetailed('-100777', 'موضوع');

        $this->assertTrue($result->uncertain);
        $this->assertFalse($result->isCreated());
        $this->assertNull($result->topicId);
    }

    /** A refusal is knowledge: definitely no topic, and safe to try again. */
    public function test_a_telegram_refusal_during_topic_creation_is_a_definite_failure(): void
    {
        config()->set('starlink_intake.bot_token', 'TOKEN');
        Http::fake(['*' => Http::response(['ok' => false, 'error_code' => 400, 'description' => 'Bad Request: chat not found'], 400)]);

        $result = $this->app->make(IntakeTelegramClient::class)->createForumTopicDetailed('-100777', 'موضوع');

        $this->assertFalse($result->uncertain, 'a refusal was reported as uncertain, so it would never be retried');
        $this->assertFalse($result->isCreated());
        $this->assertSame('400', $result->errorCode);
    }

    /** A success carries the thread id, which is what the mapping stores. */
    public function test_a_created_topic_returns_its_thread_id(): void
    {
        config()->set('starlink_intake.bot_token', 'TOKEN');
        Http::fake(['*' => Http::response(['ok' => true, 'result' => ['message_thread_id' => 4242]])]);

        $result = $this->app->make(IntakeTelegramClient::class)->createForumTopicDetailed('-100777', 'موضوع');

        $this->assertTrue($result->isCreated());
        $this->assertSame(4242, $result->topicId);
        $this->assertFalse($result->uncertain);
    }

    /**
     * A 200 that carries no thread id is uncertain too.
     *
     * Telegram said yes and told us nothing usable, so we cannot claim no topic
     * exists — the same reasoning as a dropped connection.
     */
    public function test_a_success_without_a_thread_id_is_uncertain(): void
    {
        config()->set('starlink_intake.bot_token', 'TOKEN');
        Http::fake(['*' => Http::response(['ok' => true, 'result' => []])]);

        $result = $this->app->make(IntakeTelegramClient::class)->createForumTopicDetailed('-100777', 'موضوع');

        $this->assertTrue($result->uncertain);
        $this->assertFalse($result->isCreated());
    }

    public function test_returns_false_when_token_missing(): void
    {
        config()->set('starlink_intake.bot_token', '');
        $client = $this->app->make(IntakeTelegramClient::class);
        $this->assertFalse($client->sendMessage('1', 'x'));
    }

    /**
     * A Sender whose Classification's Operator relays into this chat (restored
     * 2026-10-22), and — given one — whose Classification's Intake Group, where
     * requests go, is another chat.
     */
    private function senderRoutedTo(string $telegramId, string $relayChatId, ?string $intakeChatId = null): void
    {
        $classification = Classification::create(['name' => 'تصنيف '.$telegramId]);
        if ($intakeChatId !== null) {
            $group = IntakeGroup::create(['name' => 'مجموعة الطلبات', 'telegram_chat_id' => $intakeChatId, 'is_active' => true]);
            $classification->forceFill(['intake_group_id' => $group->id])->save();
        }
        $operator = IntakeOperator::create([
            'user_id' => User::factory()->create()->id,
            'telegram_id' => '9'.$telegramId,
            'relay_chat_id' => $relayChatId,
            'relay_enabled' => true,
            'is_active' => true,
        ]);
        $operator->assignedClassifications()->sync([$classification->id]);
        IntakeSender::create(['telegram_id' => $telegramId, 'label' => 'مرسل', 'classification_id' => $classification->id, 'is_active' => true]);
    }
}
