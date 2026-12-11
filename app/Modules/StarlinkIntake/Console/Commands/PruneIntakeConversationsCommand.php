<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Console\Commands;

use App\Modules\StarlinkIntake\Models\IntakeConversation;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeUpdateGuard;
use Illuminate\Console\Command;

final class PruneIntakeConversationsCommand extends Command
{
    protected $signature = 'intake:prune-conversations';

    protected $description = 'Delete expired intake bot wizard conversations and old update claims.';

    public function handle(IntakeUpdateGuard $updates): int
    {
        $deleted = IntakeConversation::where('expires_at', '<=', now())->delete();
        $this->info("Pruned {$deleted} expired intake conversation(s).");

        // The update-id claims only need to outlive Telegram's retry window;
        // the same hourly housekeeping keeps the table from growing for ever.
        $claims = $updates->prune();
        $this->info("Pruned {$claims} old update claim(s).");

        return self::SUCCESS;
    }
}
