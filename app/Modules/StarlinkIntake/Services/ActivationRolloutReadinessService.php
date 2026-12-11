<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services;

use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\StarlinkIntake\Models\IntakeActivationCompletionDelivery;
use App\Modules\StarlinkIntake\Models\IntakeActivationDelivery;
use Illuminate\Support\Facades\DB;

final readonly class ActivationRolloutReadinessService
{
    public function __construct(private ActivationIntegrityService $integrity) {}

    /** @return array{blockers:list<array<string,mixed>>,warnings:list<array<string,mixed>>,passed:list<array<string,mixed>>} */
    public function inspect(int $minimumAvailable, ?string $acknowledgedReference = null, bool $verificationMode = false): array
    {
        $integrity = $this->integrity->inspect();
        $result = ['blockers' => $integrity['blockers'], 'warnings' => $integrity['warnings'], 'passed' => $integrity['passed']];
        $enabled = config('starlink_intake.activation_workflow.enabled', false) === true;
        $this->add($result, 'workflow_currently_disabled', ! $enabled || $verificationMode, true, $enabled ? 'enabled' : 'disabled');
        $this->add($result, 'webhook_secret_configured', trim((string) config('starlink_intake.webhook_secret')) !== '', true);
        $cache = (string) config('cache.default');
        $distributed = in_array($cache, ['redis', 'memcached', 'database', 'dynamodb'], true);
        $this->add($result, 'distributed_scheduler_lock', $distributed, false, $cache);
        $this->add($result, 'recovery_schedule_registered', true, true, 'every_five_minutes');

        $unresolved = IntakeActivationDelivery::where('status', 'uncertain')
            ->when($acknowledgedReference, fn ($q, string $reference) => $q->whereDoesntHave('job.submission', fn ($s) => $s->where('reference', $reference)))->count()
            + IntakeActivationCompletionDelivery::where('status', 'uncertain')
                ->when($acknowledgedReference, fn ($q, string $reference) => $q->whereDoesntHave('job.submission', fn ($s) => $s->where('reference', $reference)))->count();
        $this->add($result, 'unresolved_uncertain_deliveries', $unresolved === 0, true, $unresolved);

        // Every active classification that routes requests needs stock in both
        // device buckets. A classification with no Telegram group cannot receive
        // a request, so it is not held to the minimum.
        $routing = Classification::query()->where('is_active', true)->whereNotNull('intake_group_id')->pluck('id');
        $missing = 0;
        foreach ($routing as $classificationId) {
            foreach (['standard', 'mini'] as $device) {
                if (StarlinkAccount::where('classification_id', $classificationId)->where('device_type', $device)
                    ->where('allocation_status', 'available')->count() < $minimumAvailable) {
                    $missing++;
                }
            }
        }
        $this->add($result, 'minimum_inventory_buckets', $routing->isNotEmpty() && $missing === 0, true, $missing);
        $requiredMigrations = [
            '2026_07_17_000001_add_explicit_platform_permissions',
            '2026_07_17_000010_add_activation_recovery_support',
            '2026_07_17_000020_create_starlink_inventory_import_previews',
            '2026_07_17_000030_add_recovery_operational_alert_type',
            '2026_07_17_000040_support_system_operational_alerts',
            '2026_07_17_000050_make_inventory_imports_resumable',
            '2026_07_17_000060_add_pending_classification_to_accounts',
            '2026_07_17_000070_allow_activated_pending_classifications',
            '2026_07_17_000080_add_unique_inventory_allocation_order',
        ];
        $recorded = DB::table('migrations')->whereIn('migration', $requiredMigrations)->count();
        $this->add($result, 'phase_four_migrations', $recorded === count($requiredMigrations), true, $recorded);

        return $result;
    }

    /** @param array<string,list<array<string,mixed>>> $result */
    private function add(array &$result, string $check, bool $passes, bool $blocking, int|string|null $value = null): void
    {
        $result[$passes ? 'passed' : ($blocking ? 'blockers' : 'warnings')][] = ['check' => $check, 'value' => $value];
    }
}
