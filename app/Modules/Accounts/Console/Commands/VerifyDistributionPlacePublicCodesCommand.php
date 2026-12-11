<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Console\Commands;

use App\Modules\Accounts\Services\DistributionPlacePublicCodeService;
use Illuminate\Console\Command;

/**
 * The readiness gate for anything that resolves a place by its public code.
 *
 * Exits zero only when every *active* Distribution Place has a valid, globally
 * unique code, and no stored code anywhere is malformed. Anything else exits
 * non-zero, which is what a deployment script should branch on.
 *
 * An inactive place with no code is reported separately and does not fail the
 * check: nothing routes to it, so nothing can name it, and forcing codes onto
 * archived rows would be busywork with no reader.
 *
 * Read-only. It writes nothing — not a row, not an audit event.
 *
 * Output is ids, reasons and codes. Never a name, an Entity, a Classification,
 * an account number or a Telegram id.
 */
final class VerifyDistributionPlacePublicCodesCommand extends Command
{
    protected $signature = 'places:verify-public-codes {--json : machine-readable output}';

    protected $description = 'Read-only check that every active Distribution Place has a valid, globally unique public code.';

    public const REASON_MISSING = 'active_place_without_public_code';

    public const REASON_DUPLICATE = 'public_code_not_unique';

    public const REASON_MIGRATION = 'public_code_migration_not_run';

    public function handle(DistributionPlacePublicCodeService $codes): int
    {
        $report = $codes->report();

        // Run before `migrate --force`, which a deployment script can do by
        // ordering its preflights wrongly. It still fails — but saying what is
        // wrong, rather than dying on "Unknown column 'public_code'".
        if ($report['migration_pending'] ?? false) {
            $payload = ['checked' => 0, 'failures' => [], 'reason' => self::REASON_MIGRATION, 'verified' => false];
            if ($this->option('json')) {
                $this->line((string) json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
            } else {
                $this->error('distribution_places.public_code does not exist yet.');
                $this->warn('Run `php artisan migrate --force` first, then the backfill, then this command.');
            }

            return self::FAILURE;
        }

        $failures = [];
        foreach ($report['active_missing'] as $id) {
            $failures[] = ['distribution_place_id' => $id, 'reason' => self::REASON_MISSING];
        }
        foreach ($report['invalid'] as $row) {
            // The reason is the specific defect — lowercase, wrong length,
            // internal whitespace, an ambiguous character — not a generic
            // "invalid", because the repair differs for each.
            $failures[] = ['distribution_place_id' => $row['id'], 'reason' => $row['reason']];
        }
        foreach ($report['duplicates'] as $row) {
            foreach ($row['ids'] as $id) {
                $failures[] = [
                    'distribution_place_id' => $id,
                    'reason' => self::REASON_DUPLICATE,
                    'public_code' => $row['code'],
                ];
            }
        }

        usort($failures, fn (array $a, array $b): int => [$a['distribution_place_id'], $a['reason']]
            <=> [$b['distribution_place_id'], $b['reason']]);

        $verified = $failures === [];

        $payload = [
            'checked' => $report['total'],
            'active_with_code' => $report['total'] - count($report['active_missing']) - count($report['inactive_missing']),
            'inactive_without_code' => $report['inactive_missing'],
            'failures' => $failures,
            'verified' => $verified,
        ];

        if ($this->option('json')) {
            $this->line((string) json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

            return $verified ? self::SUCCESS : self::FAILURE;
        }

        $this->info(sprintf('Checked %d Distribution Place(s).', $payload['checked']));
        if ($report['inactive_missing'] !== []) {
            $this->line(sprintf(
                '  %d inactive place(s) have no code. Reported, not failed — nothing routes to them.',
                count($report['inactive_missing']),
            ));
        }
        foreach ($failures as $failure) {
            $this->error(sprintf(
                '  place #%d: %s%s',
                $failure['distribution_place_id'],
                $failure['reason'],
                isset($failure['public_code']) ? ' ('.$failure['public_code'].')' : '',
            ));
        }

        if ($verified) {
            $this->info('Every active Distribution Place has a valid, globally unique public code.');
        } else {
            $this->line('');
            $this->warn('Not ready. Run `places:backfill-public-codes --apply` for missing codes;');
            $this->warn('an invalid or duplicated code must be resolved by hand first.');
        }

        return $verified ? self::SUCCESS : self::FAILURE;
    }
}
