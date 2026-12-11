<?php

declare(strict_types=1);

namespace Tests\Feature\TelegramAccountLookup;

use App\Modules\TelegramAccountLookup\Http\Controllers\AccountLookupWebhookController;
use App\Modules\TelegramAccountLookup\Http\Middleware\AccountLookupWebhookSecret;
use App\Modules\TelegramAccountLookup\Services\AccountLookupBotService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;

/**
 * The webhook's transport contract.
 *
 * The governing fact: Telegram retries anything that is not 2xx, and a retry
 * carries the same update_id. So once the secret is accepted the endpoint must
 * answer 200 even when processing fails, and the same update must never produce
 * two replies.
 */
final class LookupWebhookTest extends LookupTestCase
{
    use RefreshDatabase;

    private const URL = '/api/telegram-account-lookup/webhook';

    private const SECRET = 'test-secret-not-a-real-one';

    public function test_a_correct_secret_is_accepted_and_the_update_is_handled(): void
    {
        $user = $this->linkedUser('700100');
        $this->grant($user, ['classification_id' => $this->shams->id]);
        $this->account('500', $this->zuhur);

        $this->postJson(self::URL, $this->update('700100', '500'), [
            'X-Telegram-Bot-Api-Secret-Token' => self::SECRET,
        ])->assertOk()->assertExactJson(['ok' => true]);

        $this->assertStringContainsString('تم العثور', $this->telegram->lastText());
    }

    public function test_a_missing_secret_is_rejected_and_nothing_is_sent(): void
    {
        $this->postJson(self::URL, $this->update('700100', '500'))
            ->assertStatus(403)
            ->assertExactJson(['ok' => false]);

        $this->assertSame(0, $this->telegram->count());
    }

    public function test_a_wrong_secret_is_rejected(): void
    {
        $this->postJson(self::URL, $this->update('700100', '500'), [
            'X-Telegram-Bot-Api-Secret-Token' => 'not-the-secret',
        ])->assertStatus(403);

        $this->assertSame(0, $this->telegram->count());
    }

    public function test_an_unconfigured_secret_refuses_every_request(): void
    {
        config()->set('telegram_account_lookup.webhook_secret', '');

        $this->postJson(self::URL, $this->update('700100', '500'), [
            'X-Telegram-Bot-Api-Secret-Token' => self::SECRET,
        ])->assertStatus(503);
    }

    public function test_an_oversized_body_is_rejected(): void
    {
        config()->set('telegram_account_lookup.webhook.max_body_bytes', 128);

        $update = $this->update('700100', '500');
        $update['message']['padding'] = str_repeat('x', 512);

        $this->postJson(self::URL, $update, [
            'X-Telegram-Bot-Api-Secret-Token' => self::SECRET,
        ])->assertStatus(413);

        $this->assertSame(0, $this->telegram->count());
    }

    public function test_a_retried_update_is_answered_once(): void
    {
        $user = $this->linkedUser('700100');
        $this->grant($user, ['classification_id' => $this->shams->id]);
        $this->account('500', $this->zuhur);
        $update = $this->update('700100', '500', '5150');

        $this->postUpdate($update)->assertOk();
        $this->postUpdate($update)->assertOk();

        // Telegram retried; the sender is not told twice.
        $this->assertSame(1, $this->telegram->count());
        $this->assertDatabaseHas('audit_events', [
            'module' => 'telegram-lookup', 'action' => 'lookup.duplicate_update',
        ]);
    }

    public function test_a_malformed_update_is_answered_safely(): void
    {
        $this->postUpdate(['nonsense' => true])->assertOk()->assertExactJson(['ok' => true]);
        $this->postUpdate([])->assertOk();
        $this->postUpdate(['update_id' => '1', 'message' => 'not-an-array'])->assertOk();

        $this->assertSame(0, $this->telegram->count());
    }

    public function test_an_unsupported_update_type_is_ignored_without_error(): void
    {
        // Edited messages, joins, callback queries: not lookups, not failures.
        $this->postUpdate([
            'update_id' => '77',
            'edited_message' => ['chat' => ['id' => '700100'], 'text' => '500'],
        ])->assertOk();

        $this->postUpdate([
            'update_id' => '78',
            'message' => ['chat' => ['id' => '700100'], 'sticker' => ['file_id' => 'x']],
        ])->assertOk();

        $this->assertSame(0, $this->telegram->count());
    }

    public function test_an_internal_failure_still_answers_ok(): void
    {
        $user = $this->linkedUser('700100');
        $this->grant($user, ['classification_id' => $this->shams->id]);
        $this->account('500', $this->zuhur);
        // A genuine mid-processing database failure, rather than a mocked one:
        // the pending-selection lookup will throw.
        Schema::drop('telegram_lookup_conversations');

        // A 5xx here would make Telegram retry, turning one failure into a loop.
        $this->postUpdate($this->update('700100', '500', '9001'))
            ->assertOk()
            ->assertExactJson(['ok' => true]);
    }

    public function test_the_kill_switch_makes_the_webhook_inert(): void
    {
        config()->set('telegram_account_lookup.enabled', false);
        $user = $this->linkedUser('700100');
        $this->grant($user, ['classification_id' => $this->shams->id]);
        $this->account('500', $this->zuhur);

        $this->postUpdate($this->update('700100', '500'))->assertOk();

        // Deploying the code and switching the bot on are separate acts.
        $this->assertSame(0, $this->telegram->count());
    }

    public function test_the_lookup_webhook_is_a_different_route_from_the_intake_webhook(): void
    {
        $lookup = Route::getRoutes()->getByName('telegram-account-lookup.api.webhook');
        $intake = Route::getRoutes()->getByName('starlink-intake.api.telegram.webhook');

        $this->assertNotNull($lookup);
        $this->assertNotNull($intake);
        $this->assertNotSame($lookup->uri(), $intake->uri());
        // And the lookup secret must not open the intake webhook.
        $this->assertNotSame(
            config('telegram_account_lookup.webhook_secret'),
            config('starlink_intake.webhook_secret'),
        );
    }

    public function test_the_webhook_route_carries_an_endpoint_throttle(): void
    {
        $middleware = Route::getRoutes()->getByName('telegram-account-lookup.api.webhook')->gatherMiddleware();

        $throttles = array_filter(
            $middleware,
            fn ($m): bool => is_string($m) && str_starts_with($m, 'throttle:'),
        );
        $this->assertNotEmpty($throttles, 'the webhook has no endpoint throttle');
    }

    public function test_the_endpoint_throttle_returns_429_once_exceeded(): void
    {
        // The route bakes its limit in when it is defined, so a low limit has to
        // be registered rather than configured.
        $this->registerThrottledWebhook(2);

        $seen = [];
        for ($i = 0; $i < 4; $i++) {
            $seen[] = $this->postJson('/__test/lookup-webhook', $this->update('700100', '500', (string) (7000 + $i)), [
                'X-Telegram-Bot-Api-Secret-Token' => self::SECRET,
            ])->status();
        }

        $this->assertContains(429, $seen, 'the endpoint throttle never engaged');
    }

    public function test_a_chat_that_exceeds_its_per_chat_limit_is_told_to_wait(): void
    {
        config()->set('telegram_account_lookup.search.per_chat_per_minute', 2);
        $user = $this->linkedUser('700100');
        $this->grant($user, ['classification_id' => $this->shams->id]);
        $this->account('500', $this->zuhur);
        $bot = $this->app->make(AccountLookupBotService::class);

        $bot->handle($this->update('700100', '500'));
        $bot->handle($this->update('700100', '500'));
        $bot->handle($this->update('700100', '500'));

        $this->assertStringContainsString('طلبات كثيرة', $this->telegram->lastText());
        $this->assertDatabaseHas('audit_events', [
            'module' => 'telegram-lookup', 'action' => 'lookup.rate_limited', 'result' => 'denied',
        ]);
    }

    public function test_the_per_chat_limit_is_per_chat(): void
    {
        config()->set('telegram_account_lookup.search.per_chat_per_minute', 1);
        $first = $this->linkedUser('700100', 'a@example.test');
        $second = $this->linkedUser('700200', 'b@example.test');
        $this->grant($first, ['classification_id' => $this->shams->id]);
        $this->grant($second, ['classification_id' => $this->shams->id]);
        $this->account('500', $this->zuhur);
        $bot = $this->app->make(AccountLookupBotService::class);

        $bot->handle($this->update('700100', '500'));
        $bot->handle($this->update('700100', '500')); // this chat is now limited
        $bot->handle($this->update('700200', '500')); // a different chat is not

        $this->assertStringContainsString('تم العثور', $this->telegram->lastText());
    }

    protected function tearDown(): void
    {
        RateLimiter::clear('tg-lookup:700100');
        RateLimiter::clear('tg-lookup:700200');
        parent::tearDown();
    }

    /** @param array<string,mixed> $update */
    private function postUpdate(array $update): TestResponse
    {
        return $this->postJson(self::URL, $update, [
            'X-Telegram-Bot-Api-Secret-Token' => self::SECRET,
        ]);
    }

    /**
     * The route's throttle middleware bakes in the configured limit at
     * definition time, so exercising a different limit means re-registering it.
     */
    private function registerThrottledWebhook(int $perMinute): void
    {
        Route::post('/__test/lookup-webhook', [
            AccountLookupWebhookController::class, 'handle',
        ])->middleware([
            AccountLookupWebhookSecret::class,
            'throttle:'.$perMinute.',1',
        ]);
    }
}
