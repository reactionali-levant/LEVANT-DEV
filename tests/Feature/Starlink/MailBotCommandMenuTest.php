<?php

declare(strict_types=1);

namespace Tests\Feature\Starlink;

use App\Modules\StarlinkHelper\Console\Commands\SetMailBotCommandsCommand;
use App\Modules\StarlinkHelper\Http\Controllers\TelegramWebhookController;
use App\Modules\StarlinkHelper\Services\RecentMailboxMessagesService;
use App\Modules\StarlinkHelper\Services\Telegram\TelegramMessageFormatter;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * The code bot's slash menu: `/emails` is discoverable, and only what the
 * webhook answers is advertised.
 *
 * The bot answered `/emails m600` for months with nothing in Telegram's menu
 * to say so. `starlink:set-telegram-commands` registers the menu; these cases
 * hold it to the webhook it describes and to Telegram's answer, so a refused
 * registration is a failed command rather than a success message over the old
 * menu. The routing and the authorization of `/emails` and `/messages`
 * themselves are held by `RecentMailboxMessagesTest`.
 */
final class MailBotCommandMenuTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('starlink_helper.telegram.bot_token', '123:TEST-TOKEN');
        config()->set('starlink_helper.telegram.api_base_url', 'https://telegram.test');
    }

    public function test_the_menu_registers_emails_and_help_and_nothing_else(): void
    {
        Http::fake(['telegram.test/*' => Http::response(['ok' => true, 'result' => true])]);

        $this->artisan('starlink:set-telegram-commands')->assertSuccessful();

        Http::assertSentCount(1);
        Http::assertSent(function (Request $request): bool {
            $menu = json_decode((string) $request['commands'], true);

            return str_ends_with($request->url(), '/bot123:TEST-TOKEN/setMyCommands')
                && array_column($menu, 'command') === ['emails', 'help']
                && $menu[0]['description'] === 'عرض آخر الرسائل من الحساب';
        });
    }

    public function test_every_advertised_command_is_one_the_webhook_answers(): void
    {
        $answered = [...TelegramWebhookController::MESSAGES_TRIGGERS, ...TelegramWebhookController::HELP_TRIGGERS];

        foreach (SetMailBotCommandsCommand::MENU as $entry) {
            $this->assertContains('/'.$entry['command'], $answered, "/{$entry['command']} is advertised and answered by nothing");
            // Telegram's own rule for a command name.
            $this->assertMatchesRegularExpression('/^[a-z0-9_]{1,32}$/', $entry['command']);
            $this->assertNotSame('', trim($entry['description']));
        }

        // One spelling of each: the alias stays accepted and stays off the
        // menu, and an account lookup is typed, never a command.
        $commands = array_column(SetMailBotCommandsCommand::MENU, 'command');
        $this->assertNotContains('messages', $commands);
        $this->assertContains('/messages', TelegramWebhookController::MESSAGES_TRIGGERS);
        foreach ($commands as $command) {
            $this->assertDoesNotMatchRegularExpression('/^(m|a|bg)[-_]?\d/', $command);
        }
    }

    public function test_a_refused_registration_fails_rather_than_reporting_success(): void
    {
        foreach ([
            Http::response(['ok' => false, 'description' => 'Bad Request: invalid command'], 400),
            // A 200 whose body says no is a refusal too.
            Http::response(['ok' => false, 'description' => 'Unauthorized'], 200),
        ] as $answer) {
            Http::fake(['telegram.test/*' => $answer]);

            $this->artisan('starlink:set-telegram-commands')
                ->expectsOutputToContain('Telegram refused the menu')
                ->assertFailed();
        }
    }

    public function test_without_a_token_nothing_is_sent_and_the_command_fails(): void
    {
        config()->set('starlink_helper.telegram.bot_token', '');
        Http::fake();

        $this->artisan('starlink:set-telegram-commands')
            ->expectsOutputToContain('TELEGRAM_BOT_TOKEN is not set')
            ->assertFailed();

        Http::assertNothingSent();
    }

    public function test_the_help_reply_names_the_command_and_its_alias_once(): void
    {
        $help = app(TelegramMessageFormatter::class)->help();

        $this->assertStringContainsString('`/emails m600`', $help);
        $this->assertSame(1, substr_count($help, '/messages'), 'the alias is missing, or the help repeats it');
    }

    public function test_registering_the_menu_opens_no_mailbox_and_logs_no_token(): void
    {
        Http::fake(['telegram.test/*' => Http::response(['ok' => false, 'description' => 'Unauthorized'], 401)]);
        $mail = $this->mock(RecentMailboxMessagesService::class);
        $mail->shouldNotReceive('fetch');
        Log::spy();

        $this->artisan('starlink:set-telegram-commands')->assertFailed();

        // The failure is logged with Telegram's status and words, and with
        // nothing that could carry the token or a mailbox's content.
        Log::shouldHaveReceived('warning')->withArgs(function (string $event, array $context = []): bool {
            return $event === 'telegram.client.set_commands_failed'
                && $context === ['status' => 401, 'description' => 'Unauthorized'];
        })->once();
    }
}
