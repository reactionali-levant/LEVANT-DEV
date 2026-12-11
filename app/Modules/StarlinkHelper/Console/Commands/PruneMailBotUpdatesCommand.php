<?php

declare(strict_types=1);

namespace App\Modules\StarlinkHelper\Console\Commands;

use App\Modules\StarlinkHelper\Services\Telegram\MailBotUpdateGuard;
use Illuminate\Console\Command;

/** Housekeeping for the mail-code bot's update-id claims. */
final class PruneMailBotUpdatesCommand extends Command
{
    protected $signature = 'starlink:prune-telegram-updates';

    protected $description = 'Delete the mail-code bot\'s expired Telegram update claims.';

    public function handle(MailBotUpdateGuard $guard): int
    {
        $this->info(sprintf('Pruned %d update claim(s).', $guard->prune()));

        return self::SUCCESS;
    }
}
