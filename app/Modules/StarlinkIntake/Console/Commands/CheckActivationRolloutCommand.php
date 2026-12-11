<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Console\Commands;

use App\Modules\StarlinkIntake\Enums\ActivationOperationalAlertType;
use App\Modules\StarlinkIntake\Services\ActivationOperationalNotifier;
use App\Modules\StarlinkIntake\Services\ActivationRolloutReadinessService;
use App\Platform\Audit\AuditLogger;
use Illuminate\Console\Command;
use Throwable;

final class CheckActivationRolloutCommand extends Command
{
    protected $signature = 'intake:activation-rollout-check
                            {--json : Emit machine-readable JSON}
                            {--verification-mode : Permit checks while the flag is already enabled}
                            {--acknowledge-uncertain= : Public request reference reviewed by operations}
                            {--minimum-available-per-bucket=1 : Required available inventory per active classification/device bucket}';

    protected $description = 'Strict read-only pre-enable activation rollout readiness check.';

    public function handle(ActivationRolloutReadinessService $readiness, ActivationOperationalNotifier $alerts, AuditLogger $audit): int
    {
        $minimum = max(1, (int) $this->option('minimum-available-per-bucket'));
        $reference = trim((string) $this->option('acknowledge-uncertain')) ?: null;
        try {
            $result = $readiness->inspect($minimum, $reference, (bool) $this->option('verification-mode'));
            $audit->record('starlink-intake', 'intake.activation.rollout_check_run', $result['blockers'] === [] ? 'success' : 'error', metadata: [
                'blocker_count' => count($result['blockers']), 'warning_count' => count($result['warnings']),
                'minimum_available_per_bucket' => $minimum, 'uncertain_acknowledgement_present' => $reference !== null,
            ]);
            if ($result['blockers'] !== []) {
                $keys = array_column($result['blockers'], 'check');
                sort($keys);
                $alerts->notifySystem(
                    ActivationOperationalAlertType::RolloutReadinessBlocker,
                    implode(',', $keys),
                    'تنبيه تشغيلي: فحص جاهزية تشغيل التفعيل يحتوي على '.count($keys).' مانعاً.',
                );
            }
        } catch (Throwable) {
            $this->error('rollout_check: application_failure');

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
        }

        return $result['blockers'] === [] ? self::SUCCESS : self::FAILURE;
    }
}
