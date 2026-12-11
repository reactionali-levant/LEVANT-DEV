<?php

declare(strict_types=1);

namespace App\Modules\TelegramAccountLookup\Console\Commands;

use App\Modules\TelegramAccountLookup\Models\TelegramLookupConversation;
use App\Modules\TelegramAccountLookup\Services\LookupUpdateGuard;
use Illuminate\Console\Command;

/**
 * Housekeeping for the lookup bot: expired dedup claims and abandoned
 * selections. Both tables are write-heavy and read-once; neither should grow
 * without bound.
 */
final class PruneLookupUpdatesCommand extends Command
{
    protected $signature = 'telegram-lookup:prune';

    protected $description = 'Delete expired account-lookup update claims and pending selections.';

    public function handle(LookupUpdateGuard $guard): int
    {
        $updates = $guard->prune();
        $conversations = TelegramLookupConversation::query()->where('expires_at', '<', now())->delete();

        $this->info(sprintf('Pruned %d update claims and %d pending selections.', $updates, $conversations));

        return self::SUCCESS;
    }
}
