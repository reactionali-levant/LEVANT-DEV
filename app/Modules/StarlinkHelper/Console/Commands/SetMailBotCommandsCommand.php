<?php

declare(strict_types=1);

namespace App\Modules\StarlinkHelper\Console\Commands;

use App\Modules\StarlinkHelper\Services\Telegram\TelegramClient;
use Illuminate\Console\Command;

/**
 * Registers the code bot's slash-command menu via setMyCommands.
 *
 * The bot answered `/emails` for months with nothing in Telegram's menu to say
 * so — only the intake bot had a registration (`intake:set-commands`) — and a
 * command nobody can discover is one nobody uses. Run once after a deploy that
 * changes the menu; Telegram keeps it until it is replaced.
 *
 * Only what the webhook answers is advertised, and only one spelling of each:
 * `/messages` stays an accepted alias and `/start` is Telegram's own button.
 * Account lookups — `m600`, `a600`, `bg-25` — are typed as they are and are
 * not commands, so they are not listed.
 */
final class SetMailBotCommandsCommand extends Command
{
    protected $signature = 'starlink:set-telegram-commands';

    protected $description = 'Register the code bot slash-command menu (/emails, /help).';

    /**
     * The menu, in the order Telegram shows it. Command names are ASCII by
     * Telegram's rule; the descriptions are what a person reads.
     *
     * @var list<array{command:string,description:string}>
     */
    public const MENU = [
        ['command' => 'emails', 'description' => 'عرض آخر الرسائل من الحساب'],
        ['command' => 'help', 'description' => 'طريقة استخدام البوت'],
    ];

    public function handle(TelegramClient $telegram): int
    {
        if ((string) config('starlink_helper.telegram.bot_token', '') === '') {
            $this->error('TELEGRAM_BOT_TOKEN is not set; nothing was registered.');

            return self::FAILURE;
        }

        // Telegram's answer decides, not the attempt: a refused menu leaves
        // the old one in place, and saying "done" would hide that.
        if (! $telegram->setMyCommands(self::MENU)) {
            $this->error('Telegram refused the menu; nothing was changed. See the log for its status.');

            return self::FAILURE;
        }

        $this->info('Code bot slash-menu set: /'.implode(', /', array_column(self::MENU, 'command')).'.');

        return self::SUCCESS;
    }
}
