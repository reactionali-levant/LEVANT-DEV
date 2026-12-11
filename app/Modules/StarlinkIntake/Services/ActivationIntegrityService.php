<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services;

use App\Models\User;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\StarlinkIntake\Enums\ActivationDeliveryStatus;
use App\Modules\StarlinkIntake\Models\IntakeActivationAction;
use App\Modules\StarlinkIntake\Models\IntakeActivationCompletionDelivery;
use App\Modules\StarlinkIntake\Models\IntakeActivationDelivery;
use App\Modules\StarlinkIntake\Models\IntakeActivationFailurePrompt;
use App\Modules\StarlinkIntake\Models\IntakeActivationJob;
use App\Modules\StarlinkIntake\Models\IntakeBotAdmin;
use App\Modules\StarlinkIntake\Models\IntakeBotSetting;
use App\Platform\Auth\Services\PlatformPermissionService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final readonly class ActivationIntegrityService
{
    public function __construct(
        private PlatformPermissionService $permissions,
        private ActivationInventoryReadinessService $inventory,
        private ActivationDestinationValidator $destinations,
    ) {}

    /** @return array{blockers:list<array<string,mixed>>,warnings:list<array<string,mixed>>,passed:list<array<string,mixed>>,inventory:array<string,mixed>} */
    public function inspect(): array
    {
        $result = ['blockers' => [], 'warnings' => [], 'passed' => []];
        $required = ['intake_activation_jobs', 'intake_activation_deliveries', 'intake_activation_completion_deliveries', 'intake_activation_reconciliations', 'platform_user_permissions', 'starlink_inventory_import_previews'];
        $this->check($result, 'schema', count(array_filter($required, fn ($table) => ! Schema::hasTable($table))) === 0, true);
        if ($result['blockers'] !== []) {
            return $result + ['inventory' => ['buckets' => [], 'anomalies' => []]];
        }
        $settings = IntakeBotSetting::find(1);
        $this->check($result, 'destinations', $this->destinations->settingsAreValid($settings), true);
        $processors = User::where('role', User::ROLE_BILLING)->whereNull('disabled_at')->whereNotNull('telegram_chat_id')->get()
            ->filter(fn (User $user) => $this->permissions->allows($user, PlatformPermissionService::ACTIVATIONS_PROCESS))->count();
        $this->check($result, 'billing_processors', $processors > 0, true, $processors);
        $alerts = IntakeBotAdmin::where('is_active', true)->where('can_receive_operational_alerts', true)->count();
        $this->check($result, 'operational_alert_recipients', $alerts > 0, true, $alerts);

        $checks = [
            'orphan_reserved_accounts' => StarlinkAccount::where('allocation_status', 'reserved')->whereDoesntHave('activeActivationJob')->count(),
            'active_jobs_without_account' => IntakeActivationJob::whereNotNull('active_slot')->whereNull('starlink_account_id')->where('status', '<>', 'waiting_for_account')->count(),
            'terminal_jobs_with_active_slot' => IntakeActivationJob::whereIn('status', ['activated', 'failed', 'cancelled'])->whereNotNull('active_slot')->count(),
            'active_jobs_without_active_slot' => IntakeActivationJob::whereIn('status', ['waiting_for_account', 'pending', 'awaiting_failure_reason', 'dispatch_failed'])->whereNull('active_slot')->count(),
            'duplicate_active_jobs' => DB::query()->fromSub(IntakeActivationJob::select('submission_id')->whereNotNull('active_slot')->groupBy('submission_id')->havingRaw('COUNT(*) > 1'), 'duplicates')->count(),
            'duplicate_active_prompts' => DB::query()->fromSub(IntakeActivationFailurePrompt::select('activation_job_id')->whereNotNull('active_slot')->groupBy('activation_job_id')->havingRaw('COUNT(*) > 1'), 'duplicates')->count(),
            'missing_delivery_pairs' => IntakeActivationJob::whereNotNull('active_slot')->whereNot('status', 'waiting_for_account')->whereHas('account')
                ->where(fn ($q) => $q->whereDoesntHave('deliveries', fn ($d) => $d->where('destination', 'activation'))
                    ->orWhereDoesntHave('deliveries', fn ($d) => $d->where('destination', 'billing')))->count(),
            'sent_activation_without_message_id' => IntakeActivationDelivery::where('destination', 'activation')->where('status', 'sent')->whereNull('telegram_message_id')->count(),
            'terminal_usable_actions' => IntakeActivationAction::whereHas('job', fn ($q) => $q->whereIn('status', ['activated', 'failed', 'cancelled']))
                ->whereNull('consumed_at')->whereNull('invalidated_at')->where('expires_at', '>', now())->count(),
            'invalid_completion_state' => IntakeActivationCompletionDelivery::where(fn ($q) => $q
                ->where(fn ($n) => $n->where('event', 'sender_success')->whereHas('job', fn ($j) => $j->where('status', '<>', 'activated')))
                ->orWhere(fn ($n) => $n->where('event', 'sender_failure')->whereHas('job', fn ($j) => $j->where('status', '<>', 'failed'))))->count(),
        ];
        foreach ($checks as $name => $count) {
            $this->check($result, $name, $count === 0, true, $count);
        }
        $staleCutoff = now()->subMinutes((int) config('starlink_intake.activation_workflow.recovery.delivery_sending_timeout_minutes', 15));
        $stale = IntakeActivationDelivery::where('status', 'sending')->where('last_attempt_at', '<=', $staleCutoff)->count()
            + IntakeActivationCompletionDelivery::where('status', 'sending')->where('last_attempt_at', '<=', $staleCutoff)->count();
        $uncertain = IntakeActivationDelivery::where('status', ActivationDeliveryStatus::Uncertain->value)->count()
            + IntakeActivationCompletionDelivery::where('status', ActivationDeliveryStatus::Uncertain->value)->count();
        $failed = IntakeActivationDelivery::where('status', 'failed')->count() + IntakeActivationCompletionDelivery::where('status', 'failed')->count();
        $this->check($result, 'stale_sending', $stale === 0, false, $stale);
        $this->check($result, 'uncertain_deliveries', $uncertain === 0, false, $uncertain);
        $this->check($result, 'failed_deliveries', $failed === 0, false, $failed);
        $inventory = $this->inventory->report();
        foreach ($inventory['anomalies'] as $name => $count) {
            $this->check($result, 'inventory_'.$name, $count === 0, true, $count);
        }

        return $result + ['inventory' => $inventory];
    }

    /** @param array<string,list<array<string,mixed>>> $result */
    private function check(array &$result, string $name, bool $passes, bool $blocking, int|string|null $value = null): void
    {
        $bucket = $passes ? 'passed' : ($blocking ? 'blockers' : 'warnings');
        $result[$bucket][] = ['check' => $name, 'value' => $value];
    }
}
