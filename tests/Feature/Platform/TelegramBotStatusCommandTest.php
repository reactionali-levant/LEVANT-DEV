<?php

declare(strict_types=1);

namespace Tests\Feature\Platform;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

/**
 * `telegram:bot-status` — the answer to "why is this bot silent?".
 *
 * Three bots, five different ways of being quiet, and every one of them looks
 * identical from a chat window. What these check is that each reason is named
 * separately, that they are all named at once rather than one per run, and
 * that nothing secret reaches the output — this is a command whose output gets
 * pasted into a chat.
 *
 * Assertions run against the captured output rather than through
 * `expectsOutputToContain`, which matches one substring per run and would have
 * silently passed the "all reasons at once" case on the strength of the first.
 */
final class TelegramBotStatusCommandTest extends TestCase
{
    // The maintenance column reads the administrator's runtime switch
    // (`telegram_bot_runtime_settings`, 2026-10-22), which lives in the database.
    use RefreshDatabase;

    private const TOKEN = '9876543:AAH-this-is-a-secret-token-value';

    private const SECRET = 'a-webhook-secret-nobody-should-see';

    protected function setUp(): void
    {
        parent::setUp();

        // A fully configured estate, so each test breaks exactly one thing.
        Config::set('starlink_helper.telegram.bot_token', self::TOKEN);
        Config::set('starlink_helper.telegram.webhook_secret', self::SECRET);
        Config::set('starlink_intake.bot_token', self::TOKEN);
        Config::set('starlink_intake.webhook_secret', self::SECRET);
        Config::set('telegram_account_lookup.bot_token', self::TOKEN);
        Config::set('telegram_account_lookup.webhook_secret', self::SECRET);
        Config::set('telegram_account_lookup.enabled', true);
        Config::set('starlink_intake.maintenance.enabled', null);
        Config::set('telegram_account_lookup.maintenance.enabled', null);
        Config::set('platform.telegram.maintenance.enabled', null);
    }

    public function test_a_fully_configured_estate_exits_zero(): void
    {
        [$code, $output] = $this->statusOf('telegram:bot-status');

        $this->assertSame(0, $code);
        $this->assertStringContainsString('can answer', $output);
    }

    public function test_the_lookup_rollout_gate_is_named_as_the_reason(): void
    {
        // The single most common cause: the bot ships inert, and an operator
        // who never set this sees a bot that accepts every update and answers
        // nobody — no reply, no error, nothing in the log.
        Config::set('telegram_account_lookup.enabled', false);

        [$code, $output] = $this->statusOf('telegram:bot-status');

        $this->assertSame(1, $code);
        $this->assertStringContainsString('TELEGRAM_ACCOUNT_LOOKUP_ENABLED', $output);
    }

    public function test_every_reason_is_reported_in_one_run(): void
    {
        // Reporting one at a time turns a single fix into three round trips
        // against a server the operator has to SSH into each time.
        Config::set('telegram_account_lookup.bot_token', '');
        Config::set('telegram_account_lookup.webhook_secret', '');
        Config::set('telegram_account_lookup.enabled', false);

        [$code, $output] = $this->statusOf('telegram:bot-status --json');

        $this->assertSame(1, $code);
        $this->assertStringContainsString('no bot token', $output);
        $this->assertStringContainsString('no webhook secret', $output);
        $this->assertStringContainsString('rollout gate off', $output);
    }

    public function test_maintenance_is_reported_but_is_not_a_failure(): void
    {
        // It is a decision, not a fault. A command that went red on a
        // deliberate act would train people to ignore it.
        Config::set('telegram_account_lookup.maintenance.enabled', 'true');

        [$code, $output] = $this->statusOf('telegram:bot-status');

        $this->assertSame(0, $code);
        $this->assertStringContainsString('maintenance mode', $output);
    }

    public function test_it_says_which_switch_turned_maintenance_on(): void
    {
        // Editing the global while a per-bot override is present changes
        // nothing at all, and looks exactly like the change not taking effect.
        Config::set('platform.telegram.maintenance.enabled', 'true');
        Config::set('telegram_account_lookup.maintenance.enabled', 'false');

        [, $output] = $this->statusOf('telegram:bot-status --json');

        // Intake inherited the global and is down; lookup overrode it and is up.
        $this->assertStringContainsString('"maintenance_source": "global"', $output);
        $this->assertStringContainsString('"maintenance_source": "bot"', $output);
        $this->assertMatchesRegularExpression('/"bot": "starlink-intake".+?"maintenance": true/s', $output);
        $this->assertMatchesRegularExpression('/"bot": "telegram-account-lookup".+?"maintenance": false/s', $output);
    }

    public function test_no_token_or_secret_ever_reaches_the_output(): void
    {
        Http::fake([
            '*' => Http::response(['ok' => true, 'result' => [
                'url' => 'https://sl-helper.example/api/telegram-account-lookup/webhook',
                'pending_update_count' => 3,
                'last_error_message' => 'Wrong response from the webhook: 500',
            ]]),
        ]);

        [, $output] = $this->statusOf('telegram:bot-status --remote --json');

        $this->assertStringNotContainsString(self::TOKEN, $output);
        $this->assertStringNotContainsString(self::SECRET, $output);
        // And it did report the parts worth having.
        $this->assertStringContainsString('pending_update_count', $output);
        $this->assertStringContainsString('Wrong response from the webhook', $output);
    }

    public function test_an_unreachable_telegram_is_reported_rather_than_thrown(): void
    {
        // A diagnostic that dies on a network error has answered none of the
        // questions it could have answered offline.
        Http::fake(fn () => throw new RuntimeException('dns failure'));

        [$code, $output] = $this->statusOf('telegram:bot-status --remote');

        $this->assertSame(0, $code);
        $this->assertStringContainsString('could not reach Telegram', $output);
        // The offline answers still arrived.
        $this->assertStringContainsString('can answer', $output);
    }

    /** @return array{int,string} */
    private function statusOf(string $command): array
    {
        $code = Artisan::call($command);

        return [$code, Artisan::output()];
    }
}
