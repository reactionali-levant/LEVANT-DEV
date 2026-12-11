<?php

declare(strict_types=1);

namespace Tests\Feature\TelegramAccountLookup;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;

/**
 * The local fake-webhook command.
 *
 * It is how the whole flow gets exercised without a bot token and without ever
 * registering a webhook — so the test also asserts that no HTTP request leaves
 * the process.
 */
final class SimulateLookupUpdateCommandTest extends LookupTestCase
{
    use RefreshDatabase;

    public function test_it_prints_the_reply_and_sends_no_http_request(): void
    {
        Http::preventStrayRequests();
        $user = $this->linkedUser('700100');
        $this->grant($user, ['classification_id' => $this->shams->id]);
        $this->account('500', $this->zuhur);

        $exit = Artisan::call('telegram-lookup:simulate', ['chat' => '700100', 'text' => '500']);

        $this->assertSame(0, $exit);
        $output = Artisan::output();
        $this->assertStringContainsString('تم العثور', $output);
        // The account itself, not its distribution place — which the reply
        // used to name and no longer does for anybody.
        $this->assertStringContainsString('500', $output);
        $this->assertStringNotContainsString('مدرسة الزهور', $output);
        // Http::preventStrayRequests would have thrown had anything gone out.
    }

    public function test_it_reuses_an_update_id_to_demonstrate_deduplication(): void
    {
        $user = $this->linkedUser('700100');
        $this->grant($user, ['classification_id' => $this->shams->id]);
        $this->account('500', $this->zuhur);

        Artisan::call('telegram-lookup:simulate', [
            'chat' => '700100', 'text' => '500', '--update-id' => '4242',
        ]);
        Artisan::call('telegram-lookup:simulate', [
            'chat' => '700100', 'text' => '500', '--update-id' => '4242',
        ]);

        $this->assertStringContainsString('already processed', Artisan::output());
    }

    public function test_it_shows_the_refusal_for_an_unlinked_chat(): void
    {
        Artisan::call('telegram-lookup:simulate', ['chat' => '999999', 'text' => '500']);

        $this->assertStringContainsString('غير مصرح', Artisan::output());
    }

    public function test_it_refuses_to_run_outside_local_and_testing(): void
    {
        $this->app->detectEnvironment(fn (): string => 'production');

        $exit = Artisan::call('telegram-lookup:simulate', ['chat' => '700100', 'text' => '500']);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('local development only', Artisan::output());
    }
}
