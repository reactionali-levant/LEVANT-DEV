<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Console\Commands;

use App\Modules\StarlinkIntake\Services\Identity\IdentityBackfillService;
use Illuminate\Console\Command;

/**
 * Link the identity records that can be matched without guessing.
 *
 * Dry by default. `--apply` is the only thing that writes, and even then it
 * only links records where exactly one active user shares the record's Telegram
 * chat id and holds the matching role. Everything else is reported and left for
 * a person.
 *
 * Idempotent: a second run finds the linked records no longer matchable and
 * does nothing.
 *
 * A linked sender is still not a finished sender — its entity cannot be
 * inferred from anything stored and has to be assigned explicitly.
 */
final class BackfillPlatformIdentitiesCommand extends Command
{
    protected $signature = 'intake:backfill-platform-identities
        {--apply : write the safe matches; without it nothing is changed}
        {--dry-run : explicit no-op, the default behaviour}
        {--json : machine-readable output}';

    protected $description = 'Link intake senders and supervisors to platform users by exact Telegram chat id.';

    public function handle(IdentityBackfillService $identities): int
    {
        $apply = (bool) $this->option('apply');

        if (! $apply) {
            $report = $identities->report();
            $payload = [
                'mode' => 'dry-run',
                'would_link' => [
                    'senders' => count($report['senders']['matchable']),
                    'supervisors' => count($report['supervisors']['matchable']),
                ],
                'conflicts' => [
                    'senders' => count($report['senders']['conflicts']),
                    'supervisors' => count($report['supervisors']['conflicts']),
                ],
                'senders_still_needing_an_entity' => count($report['senders']['incomplete']),
            ];

            $this->output($payload);
            $this->comment('Nothing was written. Re-run with --apply to link the safe matches.');

            return self::SUCCESS;
        }

        // No actor: a console run is nobody. The audit entry records the
        // operation with a null actor rather than attributing it to a person
        // who did not perform it.
        $applied = $identities->apply(null);

        $this->output(['mode' => 'apply'] + $applied);
        if ($applied['skipped'] > 0) {
            // A record that was matchable in the snapshot and not under the
            // lock: something changed in between, and it is reported rather
            // than forced.
            $this->warn(sprintf('%d record(s) changed between the report and the write and were left alone.', $applied['skipped']));
        }
        $this->comment('Senders linked here still need an entity assigned; run intake:report-platform-identities.');

        return self::SUCCESS;
    }

    /** @param array<string,mixed> $payload */
    private function output(array $payload): void
    {
        if ($this->option('json')) {
            $this->line((string) json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

            return;
        }

        foreach ($payload as $key => $value) {
            $this->line(sprintf('  %-34s %s', $key, is_array($value) ? json_encode($value) : (string) $value));
        }
    }
}
