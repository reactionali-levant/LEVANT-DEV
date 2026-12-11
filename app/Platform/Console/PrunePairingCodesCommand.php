<?php

declare(strict_types=1);

namespace App\Platform\Console;

use App\Platform\Tokens\Services\PairingService;
use Illuminate\Console\Command;

/**
 * php artisan platform:prune-pairing-codes
 *
 * Deletes pairing codes that expired more than an hour ago and were never
 * consumed. Scheduled hourly (see routes/console.php). Safe to run any
 * time — only touches expired-and-unconsumed rows, so audit metadata is
 * preserved on consumed codes.
 */
class PrunePairingCodesCommand extends Command
{
    protected $signature   = 'platform:prune-pairing-codes';
    protected $description = 'Delete unconsumed pairing codes that expired over an hour ago.';

    public function handle(PairingService $pairing): int
    {
        $count = $pairing->pruneExpired();
        $this->info("Pruned {$count} expired pairing code(s).");
        return self::SUCCESS;
    }
}
