<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Console\Commands;

use App\Models\User;
use App\Modules\Accounts\Enums\AllocationStatus;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\StarlinkIntake\Models\IntakeBotSetting;
use App\Modules\StarlinkIntake\Services\ActivationDestinationValidator;
use App\Platform\Auth\Services\PlatformPermissionService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class DiagnoseActivationWorkflowCommand extends Command
{
    protected $signature = 'intake:activation-diagnose
                            {--allow-disabled : Accept the explicitly disabled Phase 1 rollout state}';

    protected $description = 'Safely report activation-workflow deployment readiness without exposing secrets.';

    public function handle(
        PlatformPermissionService $permissions,
        ActivationDestinationValidator $destinations,
    ): int {
        $required = [
            'starlink_accounts', 'intake_activation_jobs', 'intake_activation_deliveries',
            'intake_activation_actions', 'intake_activation_failure_prompts', 'intake_bot_settings',
            'intake_operational_alert_deliveries', 'intake_activation_completion_deliveries', 'intake_activation_reconciliations',
            'platform_permissions', 'platform_role_permissions', 'platform_user_permissions', 'starlink_inventory_import_previews',
        ];

        $missing = array_values(array_filter($required, fn (string $table): bool => ! Schema::hasTable($table)));
        $enabled = config('starlink_intake.activation_workflow.enabled', false) === true;
        $this->line('workflow_enabled: '.($enabled ? 'yes' : 'no'));
        $this->line('schema_ready: '.($missing === [] ? 'yes' : 'no'));
        if ($missing !== []) {
            $this->line('missing_tables: '.implode(', ', $missing));

            return self::FAILURE;
        }

        $requiredMigrations = [
            '2026_07_15_000001_create_starlink_accounts_table',
            '2026_07_15_000010_create_platform_permissions_tables',
            '2026_07_15_000020_extend_starlink_accounts_for_allocation',
            '2026_07_15_000030_add_activation_fields_to_intake_submissions',
            '2026_07_15_000040_create_intake_activation_workflow_tables',
            '2026_07_15_000050_create_intake_bot_settings',
            '2026_07_15_000060_add_operational_alert_permission_to_intake_bot_admins',
            '2026_07_15_000070_create_intake_operational_alert_deliveries_table',
            '2026_07_16_000001_create_activation_completion_deliveries',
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
        $recorded = DB::table('migrations')->whereIn('migration', $requiredMigrations)->pluck('migration')->all();
        $missingMigrations = array_values(array_diff($requiredMigrations, $recorded));
        $this->line('migrations_recorded: '.($missingMigrations === [] ? 'yes' : 'no'));
        if ($missingMigrations !== []) {
            $this->line('missing_migrations: '.implode(', ', $missingMigrations));

            return self::FAILURE;
        }

        if (! $enabled) {
            $this->line('workflow_status: disabled');
            $this->line('allocation_gate: blocked');
            $this->line('telegram_dispatch: installed_disabled');

            return $this->option('allow-disabled') ? self::SUCCESS : self::FAILURE;
        }

        $settings = IntakeBotSetting::find(IntakeBotSetting::SINGLETON_ID);
        $destinationsReady = $destinations->settingsAreValid($settings);

        $inventory = StarlinkAccount::where('allocation_status', AllocationStatus::Available->value)->count();
        $billingUsers = User::where('role', User::ROLE_BILLING)->whereNull('disabled_at')->whereNotNull('telegram_chat_id')->get();
        $processors = $billingUsers->filter(fn (User $user): bool => $permissions->allows($user, PlatformPermissionService::ACTIVATIONS_PROCESS))->count();

        $this->line('destinations_ready: '.($destinationsReady ? 'yes' : 'no'));
        $this->line('available_inventory_rows: '.$inventory);
        $this->line('enabled_billing_processors: '.$processors);

        $ready = $destinationsReady && $inventory > 0 && $processors > 0;
        $this->line('activation_prerequisites_ready: '.($ready ? 'yes' : 'no'));

        return $ready ? self::SUCCESS : self::FAILURE;
    }
}
