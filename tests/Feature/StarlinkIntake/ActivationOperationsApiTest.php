<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\StarlinkIntake\Enums\ActivationStatus;
use App\Modules\StarlinkIntake\Models\IntakeActivationAction;
use App\Modules\StarlinkIntake\Models\IntakeActivationJob;
use App\Modules\StarlinkIntake\Models\IntakeParty;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Console\GrantExplicitPermissionCommand;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\ResolvesClassificationForParty;
use Tests\TestCase;

final class ActivationOperationsApiTest extends TestCase
{
    use InteractsWithFreshAdmin;
    use RefreshDatabase;
    use ResolvesClassificationForParty;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('starlink_intake.activation_workflow.enabled', true);
    }

    public function test_activation_operations_reads_require_admin_and_view_permission(): void
    {
        $this->getJson('/api/platform/admin/intake/activations')->assertUnauthorized();
        $this->freshEmployee();
        $this->getJson('/api/platform/admin/intake/activations')->assertForbidden();
        $this->freshAdmin('view@example.test');
        $this->getJson('/api/platform/admin/intake/activations')->assertOk()->assertJsonPath('meta.total', 0);
    }

    public function test_regular_admin_cannot_run_sensitive_recovery_without_explicit_grant(): void
    {
        $this->freshAdmin();
        $this->postJson('/api/platform/admin/intake/activations/1/recover-allocation')
            ->assertForbidden()->assertJsonPath('code', 'permission_denied');
    }

    public function test_explicit_permission_management_requires_explicit_manager_and_fresh_two_factor(): void
    {
        $manager = $this->freshAdmin('manager@example.test');
        $target = User::factory()->create();
        $permissions = app(PlatformPermissionService::class);

        $this->getJson("/api/platform/admin/users/{$target->id}/explicit-permissions")->assertForbidden();
        $permissions->bootstrapGrant($manager, PlatformPermissionService::PERMISSIONS_MANAGE, new GrantExplicitPermissionCommand);
        $this->postJson("/api/platform/admin/users/{$target->id}/explicit-permissions", [
            'permission' => PlatformPermissionService::ACTIVATIONS_RECOVER,
        ])->assertOk();
        $this->assertTrue($permissions->hasExplicitPermission($target->fresh(), PlatformPermissionService::ACTIVATIONS_RECOVER));

        $this->postJson("/api/platform/admin/users/{$manager->id}/explicit-permissions", [
            'permission' => PlatformPermissionService::ACTIVATIONS_RECOVER,
        ])->assertForbidden();
        $this->withSession(['2fa_verified_at' => time() - 3600])
            ->deleteJson("/api/platform/admin/users/{$target->id}/explicit-permissions", [
                'permission' => PlatformPermissionService::ACTIVATIONS_RECOVER,
            ])->assertForbidden()->assertJsonPath('code', '2fa_fresh_required');
    }

    public function test_detail_hides_failure_reason_and_action_hash_without_explicit_permission(): void
    {
        $admin = $this->freshAdmin();
        $party = IntakeParty::query()->create(['name' => 'مدارس']);
        $submission = IntakeSubmission::query()->create([
            'reference' => 'DETAIL401', 'command' => 'new_activation', 'identifier_type' => 'serial',
            'identifier_value' => 'M1HT12345678', 'holder_name' => 'User',
            'entity' => 'Entity', 'distribution_place' => 'Place', 'device_type' => 'standard',
            'sender_telegram_id' => '500', 'classification_id' => $this->classificationFor($party), 'party_name_snapshot' => $party->name,
            'priority' => 'normal', 'status' => 'pending', 'approval_status' => 'approved', 'package' => '100gb',
        ]);
        $job = IntakeActivationJob::query()->create([
            'submission_id' => $submission->id, 'attempt_number' => 1, 'classification_id' => $this->classificationFor($party),
            'classification_name_snapshot' => $party->name, 'device_type' => 'standard', 'package' => '100gb',
            'identifier_type' => 'serial', 'identifier_value' => $submission->identifier_value, 'customer_name' => 'User',
            'entity' => 'Entity', 'distribution_place' => 'Place', 'status' => ActivationStatus::Failed,
            'failure_reason' => 'سبب خاص كامل',
        ]);
        IntakeActivationAction::query()->create([
            'activation_job_id' => $job->id, 'token_hash' => hash('sha256', 'private_token_value_12345'),
            'action' => 'fail', 'expires_at' => now()->addHour(),
        ]);

        $response = $this->getJson("/api/platform/admin/intake/activations/{$job->id}")->assertOk();
        $response->assertJsonPath('failure_reason', null)->assertJsonPath('failure_reason_visible', false);
        $this->assertStringNotContainsString('سبب خاص كامل', $response->getContent());
        $this->assertStringNotContainsString(hash('sha256', 'private_token_value_12345'), $response->getContent());

        app(PlatformPermissionService::class)->bootstrapGrant($admin, PlatformPermissionService::ACTIVATIONS_FAILURE_REASON_VIEW, new GrantExplicitPermissionCommand);
        $this->getJson("/api/platform/admin/intake/activations/{$job->id}")
            ->assertOk()->assertJsonPath('failure_reason', 'سبب خاص كامل');
    }

    public function test_disabled_workflow_manual_recovery_is_safe_conflict_without_mutation(): void
    {
        config()->set('starlink_intake.activation_workflow.enabled', false);
        $admin = $this->freshAdmin();
        app(PlatformPermissionService::class)->bootstrapGrant($admin, PlatformPermissionService::ACTIVATIONS_RECOVER, new GrantExplicitPermissionCommand);

        $this->postJson('/api/platform/admin/intake/activations/1/recover-allocation')
            ->assertConflict()->assertJsonPath('status', 'disabled');
    }
}
