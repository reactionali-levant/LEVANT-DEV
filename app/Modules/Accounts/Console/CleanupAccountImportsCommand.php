<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Console;

use App\Modules\Accounts\Services\AccountImportBatchService;
use Illuminate\Console\Command;

/**
 * Drops expired previews and prunes journals past the rollback retention
 * window. The batch row itself is kept as an audit breadcrumb.
 */
final class CleanupAccountImportsCommand extends Command
{
    protected $signature = 'accounts:cleanup-imports';

    protected $description = 'Delete expired unified-account import previews and prune expired rollback journals.';

    public function handle(AccountImportBatchService $imports): int
    {
        $removed = $imports->cleanup();
        $this->info("Removed {$removed} expired import preview(s).");

        return self::SUCCESS;
    }
}
