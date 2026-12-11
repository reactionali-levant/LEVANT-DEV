<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Console\Commands;

use App\Modules\StarlinkIntake\Enums\ActivationOperationalAlertType;
use App\Modules\StarlinkIntake\Services\ActivationIntegrityService;
use App\Modules\StarlinkIntake\Services\ActivationOperationalNotifier;
use App\Platform\Audit\AuditLogger;
use Illuminate\Console\Command;
use Throwable;

final class CheckActivationIntegrityCommand extends Command
{
    protected $signature = 'intake:activation-integrity-check {--json : Emit machine-readable JSON}';

    protected $description = 'Read-only activation workflow and inventory integrity report.';

    public function handle(ActivationIntegrityService $integrity, ActivationOperationalNotifier $alerts, AuditLogger $audit): int
    {
        try {
            $result = $integrity->inspect();
            $audit->record('starlink-intake', 'intake.activation.integrity_check_run', $result['blockers'] === [] ? 'success' : 'error', metadata: [
                'blocker_count' => count($result['blockers']), 'warning_count' => count($result['warnings']),
            ]);
            if ($result['blockers'] !== []) {
                $keys = array_column($result['blockers'], 'check');
                sort($keys);
                $alerts->notifySystem(
                    ActivationOperationalAlertType::IntegrityCheckBlocker,
                    implode(',', $keys),
                    'تنبيه تشغيلي: كشف فحص سلامة التفعيل عن '.count($keys).' مانعاً.',
                );
            }
        } catch (Throwable) {
            $this->error('integrity_check: application_failure');

            return self::FAILURE;
        }
        if ($this->option('json')) {
            $this->line((string) json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        } else {
            foreach (['blockers', 'warnings', 'passed'] as $section) {
                $this->line($section.': '.count($result[$section]));
                foreach ($result[$section] as $row) {
                    $this->line(' - '.$row['check'].($row['value'] === null ? '' : ': '.$row['value']));
                }
            }
            /*
             * The V2 inventory contract (`ActivationInventoryReadinessService`):
             * ready / in_flight / activated per classification and device type.
             * This printed the retired V1 queue keys (available, reserved,
             * waiting_jobs, shortage) and crashed on the first real bucket —
             * an undefined array key in production. The anomalies are already
             * reported above as `inventory_*` checks.
             */
            $this->line('inventory_buckets: '.count($result['inventory']['buckets']));
            foreach ($result['inventory']['buckets'] as $bucket) {
                $classification = $bucket['classification'] ?? 'unclassified';
                $this->line(" - {$classification}/{$bucket['device_type']}: ready={$bucket['ready']} in_flight={$bucket['in_flight']} activated={$bucket['activated']}");
            }
        }

        return $result['blockers'] === [] ? self::SUCCESS : self::FAILURE;
    }
}
