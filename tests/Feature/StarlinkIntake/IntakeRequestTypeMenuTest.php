<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Modules\StarlinkIntake\Services\Commands\CommandRegistry;
use App\Modules\StarlinkIntake\Services\Commands\PublicRequestTypes;
use App\Modules\StarlinkIntake\Services\Commands\RequestDestinationMode;
use App\Modules\StarlinkIntake\Services\IntakeBotService;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeMessageCatalog;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeTelegramClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Every way into the bot offers every request type the bot accepts.
 *
 * Written after the owner's menu showed four options for a bot that had six
 * request types. Stop, temporary stop and reactivation were implemented,
 * routed, and covered by their own tests — the flows worked. What had not kept
 * up were the surfaces that tell a sender the flows exist: the slash menu, the
 * help, and the "I did not understand" reply. Only the inline keyboard was
 * current, which is why the gap survived review: the code showed six
 * everywhere anyone thought to look.
 *
 * So these assert reachability rather than implementation, and they assert it
 * in both directions — nothing offered that the bot refuses, nothing accepted
 * that no surface mentions. A seventh command added to the registry fails this
 * file until it appears in the menu.
 */
final class IntakeRequestTypeMenuTest extends TestCase
{
    // Only the slash-menu case needs it — `intake:set-commands` reads the
    // operator table to scope their menu — but the trait is per-class.
    use RefreshDatabase;

    /** @return array<int,array<int,array<string,string>>> */
    private function mainMenuKeyboard(): array
    {
        $method = new ReflectionMethod(IntakeBotService::class, 'mainMenuKeyboard');
        $method->setAccessible(true);

        return $method->invoke(app(IntakeBotService::class));
    }

    public function test_the_offered_types_are_exactly_the_types_the_bot_accepts(): void
    {
        $accepted = app(CommandRegistry::class)->keys();
        sort($accepted);
        $offered = PublicRequestTypes::keys();
        sort($offered);

        // Both directions on purpose. Equality one way would let a type be
        // offered that no handler serves; the other way would let a handler
        // exist that nothing offers — which is the defect this file exists for.
        $this->assertSame($accepted, $offered);
    }

    /**
     * The three that were missing, named individually.
     *
     * A set-equality assertion passes if both sides are wrong together. These
     * do not: they state the specific flows the owner reported as absent, so
     * the test still fails if somebody trims both lists to match.
     */
    public function test_the_existing_account_flows_are_all_offered(): void
    {
        foreach ([
            'password_change',
            'fault',
            'device_stop',
            'device_temporary_stop',
            'stopped_device_reactivation',
            // Named individually for the same reason as the three above: a
            // real type must never exist only in a handler (2026-10-03).
            'plan_change',
        ] as $key) {
            $this->assertContains($key, PublicRequestTypes::keys(), "{$key} is not offered anywhere");
        }
    }

    public function test_every_offered_keyword_and_slash_command_resolves_to_its_own_type(): void
    {
        $registry = app(CommandRegistry::class);

        foreach (PublicRequestTypes::all() as $key => $type) {
            // The Arabic word the help tells people to type.
            $this->assertSame(
                $key,
                $registry->resolve($type['keyword']),
                "the keyword «{$type['keyword']}» does not start {$key}",
            );

            // The ASCII alias the slash menu registers.
            $this->assertSame(
                $key,
                $registry->resolve('/'.$type['command']),
                "/{$type['command']} does not start {$key}",
            );

            // The Arabic slash alias the menu description quotes. Asserted
            // because a description may only advertise a command that exists:
            // «/تغيير كلمة المرور» reads fine and is not a command, since a
            // Telegram command cannot contain a space.
            $this->assertSame(
                $key,
                $registry->resolve($type['slash']),
                "{$type['slash']} does not start {$key}",
            );
            $this->assertStringNotContainsString(
                ' ',
                $type['slash'],
                "{$type['slash']} cannot be a Telegram command — it contains a space",
            );
        }
    }

    public function test_the_inline_keyboard_offers_every_type_and_each_button_carries_its_own_callback(): void
    {
        $rows = $this->mainMenuKeyboard();
        $buttons = [];
        foreach ($rows as $row) {
            foreach ($row as $button) {
                $buttons[$button['callback_data']] = $button['text'];
            }
        }

        foreach (PublicRequestTypes::all() as $key => $type) {
            $this->assertArrayHasKey($type['callback'], $buttons, "no button starts {$key}");
            $this->assertSame($type['menu'], $buttons[$type['callback']]);
        }

        /*
         * The three lookups are not request types, and are all offered.
         *
         * `menu:devices` joined them: a requester could look ONE device up by
         * its number and had no way to see the devices they are allowed to see
         * at all. Different questions, so the single lookup stays.
         */
        $this->assertArrayHasKey('menu:status', $buttons);
        $this->assertArrayHasKey('menu:device', $buttons);
        $this->assertArrayHasKey('menu:devices', $buttons);
        $this->assertCount(count(PublicRequestTypes::keys()) + 3, $buttons);
    }

    public function test_the_help_and_the_unknown_reply_name_every_type(): void
    {
        $catalog = app(IntakeMessageCatalog::class);
        $help = $catalog->help();
        $unknown = $catalog->unknown();

        foreach (PublicRequestTypes::all() as $key => $type) {
            $this->assertStringContainsString($type['keyword'], $help, "help does not offer {$key}");
            $this->assertStringContainsString($type['label'], $help, "help does not name {$key}");
            $this->assertStringContainsString($type['keyword'], $unknown, "the unknown reply does not offer {$key}");
        }

        // The inquiry route survives being generated rather than written out.
        $this->assertStringContainsString('رقم الطلب', $help);
        $this->assertStringContainsString('رقم الطلب', $unknown);
    }

    /**
     * The menu must not quietly change which flow a type takes.
     *
     * A new activation names a destination; everything else is filed against an
     * account that already exists and is matched on its number. Getting this
     * backwards would file a stop request against a branch instead of a device.
     */
    public function test_each_offered_type_keeps_its_routing_rule(): void
    {
        $registry = app(CommandRegistry::class);

        $this->assertSame(
            RequestDestinationMode::NewDestination,
            $registry->destinationModeFor('new_activation'),
        );
        $this->assertTrue($registry->requiresDestinationRouting('new_activation'));
        $this->assertFalse($registry->isAccountScoped('new_activation'));

        foreach (PublicRequestTypes::keys() as $key) {
            if ($key === 'new_activation') {
                continue;
            }

            $this->assertSame(
                RequestDestinationMode::ExistingAccount,
                $registry->destinationModeFor($key),
                "{$key} is not filed against an existing account",
            );
            $this->assertTrue($registry->isAccountScoped($key));
            $this->assertFalse($registry->requiresDestinationRouting($key));
        }
    }

    /**
     * The slash menu, which is the surface the owner was actually looking at.
     *
     * `intake:set-commands` is what Telegram shows in the "/" list, and it had
     * four entries. Asserted through the command rather than by reading the
     * array, because the registration is the behaviour: a list that is correct
     * and never sent is the same outage.
     */
    public function test_the_slash_command_menu_registers_every_type(): void
    {
        $sent = [];
        $this->instance(
            IntakeTelegramClient::class,
            new class($sent) extends IntakeTelegramClient
            {
                /** @param array<int,array{commands:array<int,array<string,string>>,scope:?array}> $sent */
                public function __construct(public array &$sent)
                {
                    // Deliberately not calling the parent: this stands in for
                    // the network, and nothing here needs a token or a client.
                }

                public function setMyCommands(array $commands, ?array $scope = null): bool
                {
                    $this->sent[] = ['commands' => $commands, 'scope' => $scope];

                    return true;
                }
            },
        );

        $this->artisan('intake:set-commands')->assertSuccessful();

        $default = null;
        foreach ($sent as $call) {
            if ($call['scope'] === null) {
                $default = $call['commands'];
            }
        }

        $this->assertNotNull($default, 'no default-scope command menu was registered');

        $registered = array_column($default, 'command');
        foreach (PublicRequestTypes::all() as $key => $type) {
            $this->assertContains($type['command'], $registered, "the slash menu does not offer {$key}");
        }

        // Both lookups stay, and nothing else creeps in. The device lookup
        // joined the menu because it existed only as a button and as free
        // text — the same shape of gap this file was written for.
        $this->assertContains('status', $registered);
        $this->assertContains('device', $registered);
        // `/devices` is the list. Registered as ASCII because a Telegram
        // command NAME must be — the Arabic «أجهزتي» is typed text the bot
        // matches, and the description is where it is named.
        $this->assertContains('devices', $registered);
        $this->assertCount(count(PublicRequestTypes::keys()) + 3, $registered);

        $descriptions = array_column($default, 'description', 'command');
        $this->assertSame('استعلام عن جهاز', $descriptions['device']);
        $this->assertStringContainsString('أجهزتي', $descriptions['devices']);
    }

    /**
     * Operator commands are not request types.
     *
     * /mine, /req and /note are registered against operator chats only. If one
     * of them ever appeared in this list it would be offered to every sender,
     * which is a permissions change wearing a menu fix.
     */
    public function test_operator_only_commands_are_not_offered_to_senders(): void
    {
        foreach (['mine', 'req', 'note'] as $operatorCommand) {
            foreach (PublicRequestTypes::all() as $type) {
                $this->assertNotSame($operatorCommand, $type['command']);
            }
        }
    }
}
