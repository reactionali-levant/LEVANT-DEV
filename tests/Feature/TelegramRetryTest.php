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

class TelegramRetryTest extends TestCase
{
    use RefreshDatabase;

    public function test_not_found_triggers_retries_and_then_succeeds(): void
    {
        config()->set('starlink_helper.telegram.retry_attempts', 2);
        config()->set('starlink_helper.telegram.retry_delay_ms', 0);

        $user = User::factory()->create(['is_admin' => true, 'telegram_chat_id' => '777']);

        $client = Mockery::mock(TelegramClient::class);
        $client->shouldReceive('sendMessage')->andReturnTrue();
        $this->app->instance(TelegramClient::class, $client);

        $mail = Mockery::mock(MailCodeService::class);
        $mail->shouldReceive('fetchLatest')
            ->times(3)
            ->andReturn(
                new CodeResult(status: CodeResult::STATUS_NOT_FOUND),
                new CodeResult(status: CodeResult::STATUS_NOT_FOUND),
                new CodeResult(status: CodeResult::STATUS_FOUND, code: '123456'),
            );
        $this->app->instance(MailCodeService::class, $mail);

        $this->withHeaders(['X-Telegram-Bot-Api-Secret-Token' => 'test-webhook-secret'])
            ->postJson('/api/starlink/telegram/webhook', $this->payload(777, 'm600'))
            ->assertOk();
    }

    public function test_empty_mailbox_also_triggers_retries(): void
    {
        // Real-world: user clicks "send code" then immediately asks the bot.
        // First scan sees an empty mailbox; the email arrives a moment later.
        config()->set('starlink_helper.telegram.retry_attempts', 2);
        config()->set('starlink_helper.telegram.retry_delay_ms', 0);

        $user = User::factory()->create(['is_admin' => true, 'telegram_chat_id' => '779']);

        $client = Mockery::mock(TelegramClient::class);
        $client->shouldReceive('sendMessage')->andReturnTrue();
        $this->app->instance(TelegramClient::class, $client);

        $mail = Mockery::mock(MailCodeService::class);
        $mail->shouldReceive('fetchLatest')
            ->times(3)
            ->andReturn(
                new CodeResult(status: CodeResult::STATUS_EMPTY),
                new CodeResult(status: CodeResult::STATUS_EMPTY),
                new CodeResult(status: CodeResult::STATUS_FOUND, code: '424242'),
            );
        $this->app->instance(MailCodeService::class, $mail);

        $this->withHeaders(['X-Telegram-Bot-Api-Secret-Token' => 'test-webhook-secret'])
            ->postJson('/api/starlink/telegram/webhook', $this->payload(779, 'm600'))
            ->assertOk();
    }

    public function test_mixed_empty_then_not_found_then_found_retries_through(): void
    {
        // Both retryable statuses can occur in the same retry sequence —
        // empty → email arrives but isn't Starlink → Starlink arrives.
        config()->set('starlink_helper.telegram.retry_attempts', 2);
        config()->set('starlink_helper.telegram.retry_delay_ms', 0);

        $user = User::factory()->create(['is_admin' => true, 'telegram_chat_id' => '780']);

        $client = Mockery::mock(TelegramClient::class);
        $client->shouldReceive('sendMessage')->andReturnTrue();
        $this->app->instance(TelegramClient::class, $client);

        $mail = Mockery::mock(MailCodeService::class);
        $mail->shouldReceive('fetchLatest')
            ->times(3)
            ->andReturn(
                new CodeResult(status: CodeResult::STATUS_EMPTY),
                new CodeResult(status: CodeResult::STATUS_NOT_FOUND),
                new CodeResult(status: CodeResult::STATUS_FOUND, code: '111222'),
            );
        $this->app->instance(MailCodeService::class, $mail);

        $this->withHeaders(['X-Telegram-Bot-Api-Secret-Token' => 'test-webhook-secret'])
            ->postJson('/api/starlink/telegram/webhook', $this->payload(780, 'm600'))
            ->assertOk();
    }

    public function test_auth_error_does_not_retry(): void
    {
        config()->set('starlink_helper.telegram.retry_attempts', 5);
        config()->set('starlink_helper.telegram.retry_delay_ms', 0);

        $user = User::factory()->create(['is_admin' => true, 'telegram_chat_id' => '888']);

        $client = Mockery::mock(TelegramClient::class);
        $client->shouldReceive('sendMessage')->andReturnTrue();
        $this->app->instance(TelegramClient::class, $client);

        $mail = Mockery::mock(MailCodeService::class);
        $mail->shouldReceive('fetchLatest')
            ->once()  // not retried
            ->andReturn(new CodeResult(status: CodeResult::STATUS_AUTH_ERROR));
        $this->app->instance(MailCodeService::class, $mail);

        $this->withHeaders(['X-Telegram-Bot-Api-Secret-Token' => 'test-webhook-secret'])
            ->postJson('/api/starlink/telegram/webhook', $this->payload(888, 'unknown'))
            ->assertOk();
    }

    public function test_service_error_does_not_retry(): void
    {
        config()->set('starlink_helper.telegram.retry_attempts', 5);
        config()->set('starlink_helper.telegram.retry_delay_ms', 0);

        $user = User::factory()->create(['is_admin' => true, 'telegram_chat_id' => '889']);

        $client = Mockery::mock(TelegramClient::class);
        $client->shouldReceive('sendMessage')->andReturnTrue();
        $this->app->instance(TelegramClient::class, $client);

        $mail = Mockery::mock(MailCodeService::class);
        $mail->shouldReceive('fetchLatest')
            ->once()  // upstream broken — fail fast
            ->andReturn(new CodeResult(status: CodeResult::STATUS_SERVICE_ERROR));
        $this->app->instance(MailCodeService::class, $mail);

        $this->withHeaders(['X-Telegram-Bot-Api-Secret-Token' => 'test-webhook-secret'])
            ->postJson('/api/starlink/telegram/webhook', $this->payload(889, 'm600'))
            ->assertOk();
    }

    /** @return array<string, mixed> */
    private function payload(int $chatId, string $text): array
    {
        return [
            'update_id' => 1,
            'message' => [
                'message_id' => 1, 'date' => time(),
                'chat' => ['id' => $chatId, 'type' => 'private'],
                'from' => ['id' => $chatId, 'is_bot' => false, 'first_name' => 'T'],
                'text' => $text,
            ],
        ];
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }
}
