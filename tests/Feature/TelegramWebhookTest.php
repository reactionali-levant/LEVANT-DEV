<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Modules\StarlinkHelper\Services\DTO\CodeResult;
use App\Modules\StarlinkHelper\Services\MailCodeService;
use App\Modules\StarlinkHelper\Services\Telegram\TelegramClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

class TelegramWebhookTest extends TestCase
{
    use RefreshDatabase;

    public function test_request_without_secret_header_is_rejected(): void
    {
        $this->postJson('/api/starlink/telegram/webhook', $this->updatePayload(1, 'm600'))
            ->assertStatus(403);
    }

    public function test_unknown_chat_id_is_told_it_is_unauthorized(): void
    {
        $client = Mockery::mock(TelegramClient::class);
        $client->shouldReceive('sendMessage')
            ->once()
            ->withArgs(fn ($chatId, $text) => $chatId == 99999 && str_contains($text, 'غير مصرح'))
            ->andReturnTrue();
        $this->app->instance(TelegramClient::class, $client);

        $this->withHeaders(['X-Telegram-Bot-Api-Secret-Token' => 'test-webhook-secret'])
            ->postJson('/api/starlink/telegram/webhook', $this->updatePayload(99999, 'm600'))
            ->assertOk();

        // CRITICAL: the bot must NOT auto-create a fake user. Real
        // employees are created via the admin invite flow only.
        $this->assertDatabaseMissing('users', ['email' => 'telegram-99999@local.invalid']);
        $this->assertDatabaseMissing('users', ['telegram_chat_id' => '99999']);
    }

    public function test_disabled_user_is_treated_as_unauthorized(): void
    {
        $user = User::factory()->create([
            'is_admin'         => true,
            'telegram_chat_id' => '4242',
            'disabled_at'      => now(),
        ]);

        $client = Mockery::mock(TelegramClient::class);
        // Bot replies "unauthorized" — never reaches the IMAP path.
        $client->shouldReceive('sendMessage')
            ->once()
            ->withArgs(fn ($chatId, $text) => $chatId == 4242 && str_contains($text, 'غير مصرح'))
            ->andReturnTrue();
        $this->app->instance(TelegramClient::class, $client);

        $mail = Mockery::mock(MailCodeService::class);
        $mail->shouldNotReceive('fetchLatest');
        $this->app->instance(MailCodeService::class, $mail);

        $this->withHeaders(['X-Telegram-Bot-Api-Secret-Token' => 'test-webhook-secret'])
            ->postJson('/api/starlink/telegram/webhook', $this->updatePayload(4242, 'm600'))
            ->assertOk();

        // No code-request log was written either — disabled accounts
        // should leave no trace beyond the rejection.
        $this->assertDatabaseMissing('code_request_logs', ['user_id' => $user->id]);
    }

    public function test_authorized_user_gets_code(): void
    {
        $user = User::factory()->create(['is_admin' => true, 'telegram_chat_id' => '111']);

        // We expect the bot to send 2 messages: the "scanning" prompt and the result.
        $client = Mockery::mock(TelegramClient::class);
        $client->shouldReceive('sendMessage')->twice()->andReturnTrue();
        $this->app->instance(TelegramClient::class, $client);

        $mail = Mockery::mock(MailCodeService::class);
        $mail->shouldReceive('fetchLatest')
            ->once()
            ->with('foo600@example.test', null)
            ->andReturn(new CodeResult(status: CodeResult::STATUS_FOUND, code: '654321'));
        $this->app->instance(MailCodeService::class, $mail);

        $this->withHeaders(['X-Telegram-Bot-Api-Secret-Token' => 'test-webhook-secret'])
            ->postJson('/api/starlink/telegram/webhook', $this->updatePayload(111, 'm600'))
            ->assertOk();

        $this->assertDatabaseHas('code_request_logs', [
            'user_id' => $user->id,
            'email'   => 'foo600@example.test',
            'source'  => 'telegram',
            'success' => true,
        ]);
    }

    public function test_a_redelivered_update_scans_the_mailbox_once(): void
    {
        User::factory()->create(['is_admin' => true, 'telegram_chat_id' => '111']);

        // Two messages for ONE processing (scanning + result) — four would be
        // the re-delivery answered again.
        $client = Mockery::mock(TelegramClient::class);
        $client->shouldReceive('sendMessage')->twice()->andReturnTrue();
        $this->app->instance(TelegramClient::class, $client);

        $mail = Mockery::mock(MailCodeService::class);
        $mail->shouldReceive('fetchLatest')->once()
            ->andReturn(new CodeResult(status: CodeResult::STATUS_FOUND, code: '654321'));
        $this->app->instance(MailCodeService::class, $mail);

        foreach ([1, 2] as $attempt) {
            $this->withHeaders(['X-Telegram-Bot-Api-Secret-Token' => 'test-webhook-secret'])
                ->postJson('/api/starlink/telegram/webhook', $this->updatePayload(111, 'm600', updateId: 5150))
                ->assertOk();
        }
    }

    public function test_a_different_update_is_still_processed(): void
    {
        // The control: deduplication is by update id, not by chat or text.
        User::factory()->create(['is_admin' => true, 'telegram_chat_id' => '111']);

        $client = Mockery::mock(TelegramClient::class);
        $client->shouldReceive('sendMessage')->times(4)->andReturnTrue();
        $this->app->instance(TelegramClient::class, $client);

        $mail = Mockery::mock(MailCodeService::class);
        $mail->shouldReceive('fetchLatest')->twice()
            ->andReturn(new CodeResult(status: CodeResult::STATUS_FOUND, code: '654321'));
        $this->app->instance(MailCodeService::class, $mail);

        foreach ([6001, 6002] as $updateId) {
            $this->withHeaders(['X-Telegram-Bot-Api-Secret-Token' => 'test-webhook-secret'])
                ->postJson('/api/starlink/telegram/webhook', $this->updatePayload(111, 'm600', updateId: $updateId))
                ->assertOk();
        }
    }

    public function test_a_failure_after_the_secret_still_answers_200(): void
    {
        // A non-2xx is a Telegram retry, and a retry replays the update.
        $client = Mockery::mock(TelegramClient::class);
        $client->shouldReceive('sendMessage')->andThrow(new \RuntimeException('telegram is down'));
        $this->app->instance(TelegramClient::class, $client);

        $this->withHeaders(['X-Telegram-Bot-Api-Secret-Token' => 'test-webhook-secret'])
            ->postJson('/api/starlink/telegram/webhook', $this->updatePayload(424242, 'm600', updateId: 7001))
            ->assertOk();
    }

    /**
     * @return array<string, mixed>
     */
    private function updatePayload(int $chatId, string $text, int $updateId = 1): array
    {
        return [
            'update_id' => $updateId,
            'message'   => [
                'message_id' => 1,
                'date'       => time(),
                'chat'       => ['id' => $chatId, 'type' => 'private'],
                'from'       => ['id' => $chatId, 'is_bot' => false, 'first_name' => 'T'],
                'text'       => $text,
            ],
        ];
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }
}
