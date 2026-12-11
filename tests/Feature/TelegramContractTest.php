<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Modules\StarlinkHelper\Services\DTO\CodeResult;
use App\Modules\StarlinkHelper\Services\MailCodeService;
use App\Modules\StarlinkHelper\Services\Telegram\TelegramClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Route;
use Mockery;
use Tests\TestCase;

/**
 * Contract guard for the Telegram webhook. Each assertion maps to one of
 * the bullets the operator gave after the Hub deploy:
 *
 *   - the canonical webhook route exists
 *   - the legacy /api/telegram/webhook still 308-redirects
 *   - missing / wrong secret returns 403
 *   - correct secret + valid update returns 200
 *   - /start triggers the help message
 *   - alias text triggers the resolver + service path
 *   - the route survives `php artisan route:cache` (production deploys
 *     cache routes; a regression here would silently break the bot)
 */
class TelegramContractTest extends TestCase
{
    use RefreshDatabase;

    public function test_canonical_webhook_route_is_registered(): void
    {
        $route = Route::getRoutes()->getByName('starlink.api.telegram.webhook');
        $this->assertNotNull($route, 'starlink.api.telegram.webhook route must exist');
        $this->assertSame(['POST'], array_values($route->methods()));
        $this->assertSame('api/starlink/telegram/webhook', ltrim($route->uri(), '/'));
    }

    public function test_legacy_webhook_url_redirects_to_canonical(): void
    {
        $r = $this->postJson('/api/telegram/webhook', []);
        $r->assertStatus(308);
        $this->assertStringEndsWith(
            '/api/starlink/telegram/webhook',
            (string) $r->headers->get('Location'),
        );
    }

    public function test_missing_secret_header_returns_403(): void
    {
        $this->postJson('/api/starlink/telegram/webhook', $this->payload(1, '/start'))
            ->assertStatus(403);
    }

    public function test_wrong_secret_header_returns_403(): void
    {
        $this->withHeaders(['X-Telegram-Bot-Api-Secret-Token' => 'NOT-the-secret'])
            ->postJson('/api/starlink/telegram/webhook', $this->payload(1, '/start'))
            ->assertStatus(403);
    }

    public function test_correct_secret_returns_200(): void
    {
        // Even an unauthorised chat id replies "200 OK" so Telegram doesn't
        // retry — the bot informs the user out-of-band that they're not
        // allowed. The webhook authentication itself succeeded.
        $this->mockTelegramClientToAcceptAnyMessage();

        $this->withHeaders(['X-Telegram-Bot-Api-Secret-Token' => 'test-webhook-secret'])
            ->postJson('/api/starlink/telegram/webhook', $this->payload(424242, '/start'))
            ->assertOk();
    }

    public function test_start_command_replies_with_help_text(): void
    {
        $user = $this->grantedTelegramUser('111');

        $client = Mockery::mock(TelegramClient::class);
        $client->shouldReceive('sendMessage')
            ->once()
            ->withArgs(function ($chatId, $text) {
                return (string) $chatId === '111'
                    && str_contains($text, 'كيف تستخدم البوت');
            })
            ->andReturnTrue();
        $this->app->instance(TelegramClient::class, $client);

        $this->withHeaders(['X-Telegram-Bot-Api-Secret-Token' => 'test-webhook-secret'])
            ->postJson('/api/starlink/telegram/webhook', $this->payload(111, '/start'))
            ->assertOk();
    }

    public function test_alias_message_runs_through_code_pipeline(): void
    {
        $user = $this->grantedTelegramUser('222');

        $client = Mockery::mock(TelegramClient::class);
        // 1: "scanning…" prompt, 2: result.
        $client->shouldReceive('sendMessage')->twice()->andReturnTrue();
        $this->app->instance(TelegramClient::class, $client);

        $mail = Mockery::mock(MailCodeService::class);
        $mail->shouldReceive('fetchLatest')
            ->once()
            ->with('foo600@example.test', null)
            ->andReturn(new CodeResult(status: CodeResult::STATUS_FOUND, code: '424242'));
        $this->app->instance(MailCodeService::class, $mail);

        $this->withHeaders(['X-Telegram-Bot-Api-Secret-Token' => 'test-webhook-secret'])
            ->postJson('/api/starlink/telegram/webhook', $this->payload(222, 'm600'))
            ->assertOk();

        $this->assertDatabaseHas('code_request_logs', [
            'source'  => 'telegram',
            'email'   => 'foo600@example.test',
            'success' => true,
        ]);
    }

    public function test_route_survives_route_cache(): void
    {
        // route:cache compiles every registered route into a single file.
        // A regression that, for example, accidentally moves the webhook
        // into a closure or behind a missing middleware alias would fail
        // the cache step on production deploys.
        $this->assertSame(0, Artisan::call('route:cache'));
        try {
            $route = Route::getRoutes()->getByName('starlink.api.telegram.webhook');
            $this->assertNotNull($route);
        } finally {
            Artisan::call('route:clear');
        }
    }

    // ------------------------------------------------------------------ helpers

    /**
     * @return array<string, mixed>
     */
    private function payload(int $chatId, string $text): array
    {
        return [
            'update_id' => 1,
            'message'   => [
                'message_id' => 1,
                'date'       => time(),
                'chat'       => ['id' => $chatId, 'type' => 'private'],
                'from'       => ['id' => $chatId, 'is_bot' => false, 'first_name' => 'T'],
                'text'       => $text,
            ],
        ];
    }

    private function grantedTelegramUser(string $telegramId): User
    {
        return User::factory()->create([
            'is_admin'         => true,
            'telegram_chat_id' => $telegramId,
        ]);
    }

    private function mockTelegramClientToAcceptAnyMessage(): void
    {
        $client = Mockery::mock(TelegramClient::class);
        $client->shouldReceive('sendMessage')->andReturnTrue();
        $this->app->instance(TelegramClient::class, $client);
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }
}
