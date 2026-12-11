<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Modules\Accounts\Enums\AllocationStatus;
use App\Modules\Accounts\Enums\DeviceType;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\StarlinkIntake\Models\IntakeBotSetting;
use App\Modules\StarlinkIntake\Models\IntakeParty;
use App\Modules\StarlinkIntake\Services\ActivationIntegrityService;
use App\Modules\StarlinkIntake\Services\ActivationRolloutReadinessService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\ResolvesClassificationForParty;
use Tests\TestCase;

final class ActivationDiagnosticsPhaseFourTest extends TestCase
{
    use RefreshDatabase;
    use ResolvesClassificationForParty;

    public function test_integrity_json_reports_blockers_without_printing_secrets(): void
    {
        config()->set('starlink_intake.webhook_secret', 'must-not-print-this');
        $this->artisan('intake:activation-integrity-check', ['--json' => true])
            ->expectsOutputToContain('"blockers"')
            ->doesntExpectOutputToContain('must-not-print-this')
            ->assertFailed();
    }

    public function test_orphan_reserved_account_is_a_blocker(): void
    {
        $party = IntakeParty::query()->create(['name' => 'مدارس', 'is_active' => true]);
        $account = StarlinkAccount::createWithNumber(['account_number' => '500']);
        $account->forceFill([
            'device_type' => DeviceType::Standard, 'classification_id' => $this->classificationFor($party),
            'allocation_status' => AllocationStatus::Reserved, 'allocation_order' => 1,
        ])->save();

        $this->artisan('intake:activation-integrity-check')
            ->expectsOutputToContain('orphan_reserved_accounts: 1')->assertFailed();
    }

    public function test_the_human_report_prints_the_v2_inventory_buckets(): void
    {
        // Regression: the text report read the retired V1 keys (available,
        // reserved, waiting_jobs, shortage) and threw "Undefined array key"
        // on the first real bucket. A ready account, an activated account and
        // an unclassified one are enough to produce V2 buckets.
        $party = IntakeParty::query()->create(['name' => 'مدارس', 'is_active' => true]);
        $classificationId = $this->classificationFor($party);
        $ready = StarlinkAccount::createWithNumber(['account_number' => '501']);
        $ready->forceFill(['device_type' => DeviceType::Standard, 'classification_id' => $classificationId, 'service_status' => 'جاهز للتفعيل'])->saveQuietly();
        $active = StarlinkAccount::createWithNumber(['account_number' => '502']);
        $active->forceFill(['device_type' => DeviceType::Standard, 'classification_id' => $classificationId, 'activated_at' => now()])->saveQuietly();
        $loose = StarlinkAccount::createWithNumber(['account_number' => 'M503']);
        $loose->forceFill(['device_type' => DeviceType::Mini, 'service_status' => 'جاهز للتفعيل'])->saveQuietly();

        $this->artisan('intake:activation-integrity-check')
            ->expectsOutputToContain('inventory_buckets: 2')
            ->expectsOutputToContain('/standard: ready=1 in_flight=0 activated=1')
            ->expectsOutputToContain('unclassified/mini: ready=1 in_flight=0 activated=0')
            ->doesntExpectOutputToContain('available=')
            ->doesntExpectOutputToContain('shortage=');
    }

    public function test_integrity_and_rollout_accept_distinct_general_destinations(): void
    {
        $settings = new IntakeBotSetting;
        $settings->forceFill([
            'id' => 1,
            'activation_group_chat_id' => '-1001', 'activation_group_topic_id' => null,
            'billing_group_chat_id' => '-1002', 'billing_group_topic_id' => null,
        ])->save();

        $integrity = app(ActivationIntegrityService::class)->inspect();
        $rollout = app(ActivationRolloutReadinessService::class)->inspect(1);

        $this->assertContains(['check' => 'destinations', 'value' => null], $integrity['passed']);
        $this->assertContains(['check' => 'destinations', 'value' => null], $rollout['passed']);
    }

    public function test_rollout_check_never_enables_flag_and_reports_cache_lock_compatibility(): void
    {
        config()->set('starlink_intake.activation_workflow.enabled', false);
        config()->set('cache.default', 'array');
        $this->artisan('intake:activation-rollout-check')
            ->expectsOutputToContain('distributed_scheduler_lock: array')->assertFailed();
        $this->assertFalse((bool) config('starlink_intake.activation_workflow.enabled'));
    }

    public function test_disabled_diagnostic_remains_successful_after_phase_four_schema(): void
    {
        $this->artisan('intake:activation-diagnose', ['--allow-disabled' => true])
            ->expectsOutput('workflow_status: disabled')->assertSuccessful();
    }
}
