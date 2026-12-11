<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Modules\StarlinkIntake\Models\IntakeSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Mockery;
use Tests\Support\Telegram\InteractsWithIntakeTelegram;
use Tests\TestCase;

final class IntakeWebhookHttpTest extends TestCase
{
    use InteractsWithIntakeTelegram;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('starlink_intake.webhook_secret', 'sek');
        $tg = $this->fakeIntakeTelegram();
    }

    /** @param array<string,mixed> $body @param array<string,string> $headers */
    private function postWebhook(array $body, array $headers = ['X-Telegram-Bot-Api-Secret-Token' => 'sek'])
    {
        return $this->postJson('/api/starlink-intake/telegram/webhook', $body, $headers);
    }

    public function test_missing_secret_header_is_rejected(): void
    {
        $this->postWebhook(['message' => ['chat' => ['id' => '1', 'type' => 'private'], 'text' => '/جديد']], [])
            ->assertStatus(403);
    }

    public function test_webhook_catches_internal_bot_exception_and_returns_ok_after_valid_secret(): void
    {
        IntakeSender::create(['telegram_id' => '1', 'label' => 'P', 'is_active' => true]);
        $this->fakeIntakeTelegram()->throwOnSendWhen(
            fn (): bool => true,
            new \RuntimeException('simulated failure'),
        );
        Log::shouldReceive('info')->zeroOrMoreTimes();
        Log::shouldReceive('warning')->zeroOrMoreTimes();
        Log::shouldReceive('error')->once()->with('intake.telegram.webhook_exception', Mockery::on(fn ($context) => $context['update_id'] === '42'
            && $context['message_id'] === 99
            && $context['chat_id'] === '1'
            && $context['exception_class'] === \RuntimeException::class
            && $context['error_code'] === 'internal_processing_failure'
            && ! array_key_exists('exception_message', $context)));

        $this->postWebhook(['update_id' => 42, 'message' => ['message_id' => 99, 'chat' => ['id' => '1', 'type' => 'private'], 'text' => '/help']])
            ->assertOk()->assertJson(['ok' => true]);
    }

    public function test_authorized_start_returns_ok_and_creates_conversation(): void
    {
        IntakeSender::create(['telegram_id' => '1', 'label' => 'P', 'is_active' => true]);
        $this->postWebhook(['message' => ['chat' => ['id' => '1', 'type' => 'private'], 'text' => '/جديد']])
            ->assertOk()->assertJson(['ok' => true]);
        $this->assertDatabaseHas('intake_conversations', ['telegram_id' => '1', 'step' => 'ask_identifier']);
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }
}
