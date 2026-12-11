<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Console\Commands;

use App\Modules\Accounts\Services\EntityPublicCodeService;
use Illuminate\Console\Command;

/**
 * The readiness gate for the branch question the intake bot asks.
 *
 * A sender covering more than one Entity is asked which one, by code. An active
 * Entity with no code cannot be offered, so the sender is shown a shorter list
 * than they hold — silently, with no error anywhere. This is the check that
 * turns that into a failed deployment step instead.
 *
 * Exits zero only when every *active* Entity has a valid code and no stored
 * code anywhere is malformed. An inactive Entity with no code is reported and
 * does not fail: nothing offers it, so nothing can name it.
 *
 * Read-only. It writes nothing — not a row, not an audit event.
 *
 * Counts only. Never a name, never a Classification, never a code — a
 * deployment log is not a place to print identifiers that route requests.
 */
final class VerifyEntityPublicCodesCommand extends Command
{
    protected $signature = 'entities:verify-public-codes {--json : machine-readable output}';

    protected $description = 'Read-only check that every active Entity has a valid public code.';

    public const REASON_MISSING = 'active_entity_without_public_code';

    public const REASON_INVALID = 'entity_public_code_malformed';

    public function handle(EntityPublicCodeService $codes): int
    {
        $report = $codes->report();

        $failures = [];
        if ($report['active_missing'] > 0) {
            $failures[] = ['reason' => self::REASON_MISSING, 'count' => $report['active_missing']];
        }
        if ($report['invalid'] > 0) {
            $failures[] = ['reason' => self::REASON_INVALID, 'count' => $report['invalid']];
        }

        $verified = $failures === [];

        if ($this->option('json')) {
            $this->line((string) json_encode([
                'checked' => $report['total'],
                'with_code' => $report['with_code'],
                'failures' => $failures,
                'verified' => $verified,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

            return $verified ? self::SUCCESS : self::FAILURE;
        }

        $this->line(sprintf('Entities: %d, with a code: %d.', $report['total'], $report['with_code']));

        if ($verified) {
            $this->info('Every active Entity has a valid public code.');

            return self::SUCCESS;
        }

        if ($report['active_missing'] > 0) {
            $this->error(sprintf('%d active Entity/Entities have no public code.', $report['active_missing']));
            $this->warn('Run `php artisan entities:backfill-public-codes --apply`.');
        }
        if ($report['invalid'] > 0) {
            $this->error(sprintf('%d row(s) hold a malformed code.', $report['invalid']));
            $this->warn('Those are a conflict to inspect, not something the backfill will overwrite.');
        }

        return self::FAILURE;
    }
}
