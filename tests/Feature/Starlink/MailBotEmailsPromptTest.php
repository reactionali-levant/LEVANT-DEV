<?php

declare(strict_types=1);

namespace Tests\Feature\Starlink;

use App\Models\User;
use App\Modules\StarlinkHelper\Services\DTO\CodeResult;
use App\Modules\StarlinkHelper\Services\DTO\RecentMessagesResult;
use App\Modules\StarlinkHelper\Services\MailCodeService;
use App\Modules\StarlinkHelper\Services\RecentMailboxMessagesService;
use App\Modules\StarlinkHelper\Services\Telegram\RecentMessagesPrompt;
use App\Modules\StarlinkHelper\Services\Telegram\TelegramClient;
use App\Modules\StarlinkHelper\Services\Telegram\TelegramMessageFormatter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * `/emails` with no device number asks for one (owner, 2026-10-15).
 *
 * The slash menu sends the command alone, so `/emails` from the menu was
 * answered «صيغة غير مقبولة» and the whole command had to be typed by hand.
 * Both forms work now: `/emails m600` in one message, or `/emails` and then
 * `m600`.
 *
 * The answer is authorised as the one-line command is — a chat that may not
 * read a mailbox cannot read it in two steps either — and the question is
 * asked once, of one user, in one chat, for five minutes.
 */
final class MailBotEmailsPromptTest extends TestCase
{
    use RefreshDatabase;

    private const CHAT = 790;

    /** @var list<string> */
    private array $sent = [];

    /** @var list<string> the addresses whose recent messages were read */
    private array $read = [];

    /** @var list<string> the addresses a code was fetched for */
    private array $codes = [];

    private int $updateId = 0;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create(['is_admin' => true, 'telegram_chat_id' => (string) self::CHAT]);

        $client = Mockery::mock(TelegramClient::class);
        $client->shouldReceive('sendMessage')->andReturnUsing(function ($chatId, $text): bool {
            $this->sent[] = (string) $text;

            return true;
        });
        $this->app->instance(TelegramClient::class, $client);

        /** @var RecentMailboxMessagesService&MockInterface $messages */
        $messages = Mockery::mock(RecentMailboxMessagesService::class);
        $messages->shouldReceive('fetch')->andReturnUsing(function (string $email): RecentMessagesResult {
            $this->read[] = $email;

            return new RecentMessagesResult(status: RecentMessagesResult::STATUS_EMPTY);
        });
        $this->app->instance(RecentMailboxMessagesService::class, $messages);

        /** @var MailCodeService&MockInterface $mail */
        $mail = Mockery::mock(MailCodeService::class);
        $mail->shouldReceive('fetchLatest')->andReturnUsing(function (string $email): CodeResult {
            $this->codes[] = $email;

            return new CodeResult(status: CodeResult::STATUS_FOUND, code: '123456');
        });
        $this->app->instance(MailCodeService::class, $mail);
    }

    public function test_a_bare_emails_asks_for_the_device_number_and_opens_nothing(): void
    {
        $this->say('/emails');

        $this->assertSame([app(TelegramMessageFormatter::class)->askAccountForMessages()], $this->sent);
        $this->assertStringNotContainsString('صيغة غير مقبولة', $this->sent[0]);
        $this->assertSame([], $this->read);
        $this->assertSame([], $this->codes);
        $this->assertDatabaseCount('code_request_logs', 0);
    }

    public function test_the_next_message_is_the_device_number(): void
    {
        $this->say('/emails');
        $this->say('m600');

        $this->assertSame(['foo600@example.test'], $this->read);
        $this->assertSame([], $this->codes, 'the answer was fetched as a code');
        $this->assertStringContainsString('صندوق الوارد فارغ', end($this->sent));
        // Recorded exactly as the one-line command records it.
        $this->assertDatabaseHas('code_request_logs', [
            'user_id' => $this->user->id,
            'email' => 'foo600@example.test',
            'alias_input' => 'm600',
            'status' => 'messages_empty',
        ]);
    }

    public function test_the_alias_asks_the_same_way(): void
    {
        $this->say('/messages');
        $this->assertSame(app(TelegramMessageFormatter::class)->askAccountForMessages(), end($this->sent));

        $this->say('m600');
        $this->assertSame(['foo600@example.test'], $this->read);
    }

    public function test_the_one_message_form_is_unchanged(): void
    {
        $this->say('/emails m600');

        $this->assertSame(['foo600@example.test'], $this->read);
        $this->assertNotContains(app(TelegramMessageFormatter::class)->askAccountForMessages(), $this->sent);
    }

    public function test_the_question_is_answered_once(): void
    {
        $this->say('/emails');
        $this->say('m600');
        $this->say('m600');

        $this->assertSame(['foo600@example.test'], $this->read);
        // The control: the second one is an ordinary code request.
        $this->assertSame(['foo600@example.test'], $this->codes);
    }

    public function test_help_or_another_command_ends_the_question(): void
    {
        $this->say('/emails');
        $this->say('/help');
        $this->say('m600');

        $this->say('/emails');
        $this->say('/emails m700');
        $this->say('m600');

        $this->assertSame(['foo700@example.test'], $this->read);
        $this->assertSame(['foo600@example.test', 'foo600@example.test'], $this->codes);
    }

    public function test_asking_again_keeps_it_open(): void
    {
        $this->say('/emails');
        $this->say('/emails');
        $this->say('m600');

        $this->assertSame(['foo600@example.test'], $this->read);
    }

    /** "/m600" is not a device number, and must not open the mailbox it sanitizes to. */
    public function test_a_slash_command_is_never_the_answer(): void
    {
        $this->say('/emails');
        $this->say('/m600');

        $this->assertSame([], $this->read);
    }

    public function test_an_unreadable_answer_is_refused_and_ends_the_question(): void
    {
        $this->say('/emails');
        $this->say('مرحبا');

        $this->assertStringContainsString('صيغة غير مقبولة', end($this->sent));
        $this->assertSame([], $this->read);

        $this->say('m600');
        $this->assertSame([], $this->read);
        $this->assertSame(['foo600@example.test'], $this->codes);
    }

    public function test_the_answer_is_authorised_like_the_command(): void
    {
        $this->user->forceFill(['is_admin' => false, 'allowed_aliases' => ['mine600@example.test']])->save();

        $this->say('/emails');
        $this->say('m600');

        $this->assertSame([], $this->read, 'a mailbox outside the allow-list was opened');
        $this->assertStringContainsString('غير مضاف ضمن صلاحياتك', end($this->sent));
        $this->assertDatabaseHas('code_request_logs', [
            'user_id' => $this->user->id,
            'email' => 'foo600@example.test',
            'success' => false,
            'status' => 'forbidden_account',
        ]);

        // The control: a mailbox they may read is read.
        $this->user->forceFill(['allowed_aliases' => ['foo600@example.test']])->save();
        $this->say('/emails');
        $this->say('m600');
        $this->assertSame(['foo600@example.test'], $this->read);
    }

    public function test_the_question_expires(): void
    {
        $this->say('/emails');
        $this->travel(RecentMessagesPrompt::TTL_SECONDS + 1)->seconds();
        $this->say('m600');

        $this->assertSame([], $this->read);
        $this->assertSame(['foo600@example.test'], $this->codes);
    }

    public function test_the_question_belongs_to_its_chat(): void
    {
        User::factory()->create(['is_admin' => true, 'telegram_chat_id' => '791']);

        $this->say('/emails');
        $this->say('m600', 791);

        $this->assertSame([], $this->read, "another chat answered this chat's question");
        $this->assertSame(['foo600@example.test'], $this->codes);

        $this->say('m600');
        $this->assertSame(['foo600@example.test'], $this->read);
    }

    public function test_a_chat_relinked_to_somebody_else_inherits_no_question(): void
    {
        $this->say('/emails');

        $this->user->forceFill(['telegram_chat_id' => null])->save();
        User::factory()->create(['is_admin' => true, 'telegram_chat_id' => (string) self::CHAT]);
        $this->say('m600');

        $this->assertSame([], $this->read);
        $this->assertSame(['foo600@example.test'], $this->codes);
    }

    public function test_a_disabled_user_cannot_answer(): void
    {
        $this->say('/emails');
        $this->user->forceFill(['disabled_at' => now()])->save();
        $this->say('m600');

        $this->assertSame([], $this->read);
        $this->assertSame([], $this->codes);
        $this->assertStringContainsString('غير مصرح', end($this->sent));
    }

    public function test_the_help_text_describes_both_forms(): void
    {
        $this->say('/help');

        $help = end($this->sent);
        $this->assertStringContainsString('قائمة الأوامر', $help);
        $this->assertStringContainsString('`/emails m600`', $help);
    }

    private function say(string $text, int $chat = self::CHAT): void
    {
        $this->withHeaders(['X-Telegram-Bot-Api-Secret-Token' => 'test-webhook-secret'])
            ->postJson('/api/starlink/telegram/webhook', [
                // Each update its own id: the bot processes an id once.
                'update_id' => ++$this->updateId,
                'message' => [
                    'message_id' => $this->updateId,
                    'date' => time(),
                    'chat' => ['id' => $chat, 'type' => 'private'],
                    'from' => ['id' => $chat, 'is_bot' => false, 'first_name' => 'T'],
                    'text' => $text,
                ],
            ])
            ->assertOk();
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }
}
