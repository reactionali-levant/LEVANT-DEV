<?php

declare(strict_types=1);

namespace App\Platform\Console;

use App\Modules\Accounts\Models\AccountImportBatch;
use App\Modules\Accounts\Services\SmartImport\SmartImportStorageService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Read-only operational health, in counts.
 *
 * The platform has a thorough audit trail and no operational surface: everything
 * that happened is recorded, and nothing says whether anything is *wrong right
 * now*. This is that surface.
 *
 * ## No identifiers, ever
 *
 * Health output gets scraped, logged, pasted into tickets and shipped to
 * dashboards, so it carries counts and ages and nothing else. No account numbers,
 * no Telegram ids, no names, no emails, no public codes, no batch references, no
 * raw error text. A metric that leaks an identifier leaks it into every system
 * that ever consumed it, and you cannot recall it.
 *
 * That also rules out high-cardinality labels. "Imports failed: 3" is operable.
 * "Imports failed: ref abc123, ref def456…" is a data export wearing a metric's
 * clothes.
 *
 * ## Exit code
 *
 * Non-zero only when a configured threshold is exceeded, so this can be wired to
 * an alert without becoming noise. Something merely unusual is reported and stays
 * quiet.
 */
final class EstateHealthCommand extends Command
{
    protected $signature = 'production:health {--json : Machine-readable output.}';

    protected $description = 'Read-only operational health for the estate. Counts only, never identifiers.';

    public function handle(SmartImportStorageService $storage): int
    {
        $thresholds = [
            'stuck_imports' => 0,
            'orphan_artifacts' => 50,
            'preview_storage_bytes' => 512 * 1024 * 1024,
            'failed_imports_recent' => 5,
        ];

        $imports = $this->imports();
        $storageStats = $this->storageStats($storage);
        $identities = $this->identities();

        $metrics = $imports + $storageStats + $identities;

        $breaches = [];
        foreach ($thresholds as $key => $limit) {
            if (isset($metrics[$key]) && is_int($metrics[$key]) && $metrics[$key] > $limit) {
                $breaches[] = ['metric' => $key, 'value' => $metrics[$key], 'threshold' => $limit];
            }
        }

        if ($this->option('json')) {
            $this->line((string) json_encode([
                'healthy' => $breaches === [],
                'metrics' => $metrics,
                'breaches' => $breaches,
                'thresholds' => $thresholds,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

            return $breaches === [] ? self::SUCCESS : self::FAILURE;
        }

        foreach ($metrics as $key => $value) {
            $this->line(sprintf('  %-34s %s', $key, is_bool($value) ? ($value ? 'yes' : 'no') : (string) $value));
        }

        $this->newLine();
        if ($breaches === []) {
            $this->line('healthy: yes');

            return self::SUCCESS;
        }

        foreach ($breaches as $breach) {
            $this->warn(sprintf(
                '  %s is %s, above the threshold of %s',
                $breach['metric'], $breach['value'], $breach['threshold'],
            ));
        }

        return self::FAILURE;
    }

    /** @return array<string,int|string|null> */
    private function imports(): array
    {
        $timeout = max(1, (int) config('accounts.import.processing_timeout_minutes'));
        $window = now()->subDay();

        $byStatus = AccountImportBatch::query()
            ->select('status', DB::raw('COUNT(*) as total'))
            ->groupBy('status')
            ->pluck('total', 'status')
            ->all();

        $oldestActive = AccountImportBatch::query()
            ->where('status', 'processing')
            ->min('processing_started_at');

        return [
            'imports_pending' => (int) ($byStatus['pending'] ?? 0),
            'imports_processing' => (int) ($byStatus['processing'] ?? 0),
            'imports_completed' => (int) ($byStatus['completed'] ?? 0),
            'imports_partial' => (int) ($byStatus['partial'] ?? 0),
            'imports_failed' => (int) ($byStatus['failed'] ?? 0),
            'oldest_active_import_minutes' => $oldestActive === null
                ? 0
                : (int) now()->diffInMinutes($oldestActive, absolute: true),
            'stuck_imports' => AccountImportBatch::query()
                ->where('status', 'processing')
                ->where('processing_started_at', '<=', now()->subMinutes($timeout))
                ->count(),
            'failed_imports_recent' => AccountImportBatch::query()
                ->where('status', 'failed')
                ->where('failed_at', '>=', $window)
                ->count(),
            'expired_previews' => AccountImportBatch::query()
                ->where('status', 'pending')
                ->where('expires_at', '<=', now())
                ->count(),
        ];
    }

    /** @return array<string,int|string|null> */
    private function storageStats(SmartImportStorageService $storage): array
    {
        try {
            $scan = $storage->scan();

            return [
                'preview_files' => $scan['uploads'] + $scan['artifacts'],
                'preview_storage_bytes' => $scan['bytes'],
                'orphan_artifacts' => $scan['orphan_artifacts'],
                'orphan_uploads' => $scan['orphan_uploads'],
                'oldest_preview_file' => $scan['oldest_iso'],
            ];
        } catch (Throwable) {
            // Storage being unreadable is itself worth reporting, but it must not
            // take the whole health check down with it.
            return [
                'preview_files' => -1,
                'preview_storage_bytes' => -1,
                'orphan_artifacts' => -1,
                'orphan_uploads' => -1,
                'oldest_preview_file' => null,
            ];
        }
    }

    /**
     * Identity and public-code readiness, in counts.
     *
     * ## Why an unmeasurable metric is -1 and never 0
     *
     * The first version of this method reported 0 whenever it could not read the
     * schema, and it could never read the schema: it looked for
     * `intake_supervisors.platform_user_id`, and neither that table nor that
     * column has ever existed. The tables are `intake_senders` and
     * `intake_party_supervisors`, and the column the identity migration adds is
     * `user_id`.
     *
     * So both counters were pinned at 0, and 0 here reads as "every identity is
     * linked". On the production estate it reported a fully linked platform while
     * all 66 senders and all 5 supervisors were unlinked — on the exact question
     * that gates entity-bound enablement.
     *
     * A check that cannot fail is worse than no check, because its green is quoted
     * as evidence. -1 is therefore "not measurable here", which is a different
     * statement from "measured, and the answer is none", and only one of them is
     * ever true when a column is missing. `storageStats()` already uses -1 for
     * unreadable storage; this follows that convention.
     *
     * -1 cannot make the estate look unhealthy by accident: `handle()` derives
     * `healthy` purely from the four import and storage thresholds, and none of
     * these three keys is among them.
     *
     * @return array<string,int>
     */
    private function identities(): array
    {
        $out = [];

        // Every place that is active but has no code yet. `-1` when the column is
        // not there at all, which is a pre-migration estate rather than a clean one.
        try {
            $out['places_missing_public_code'] = Schema::hasColumn('distribution_places', 'public_code')
                ? DB::table('distribution_places')->where('is_active', true)->whereNull('public_code')->count()
                : -1;
        } catch (Throwable) {
            $out['places_missing_public_code'] = -1;
        }

        foreach ([
            'intake_senders' => 'unlinked_senders',
            'intake_party_supervisors' => 'unlinked_supervisors',
        ] as $table => $key) {
            try {
                $out[$key] = Schema::hasColumn($table, 'user_id')
                    ? DB::table($table)->whereNull('user_id')->count()
                    : -1;
            } catch (Throwable) {
                $out[$key] = -1;
            }
        }

        return $out;
    }
}
