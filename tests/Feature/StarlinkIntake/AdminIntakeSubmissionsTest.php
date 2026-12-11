<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class AdminIntakeSubmissionsTest extends TestCase
{
    use InteractsWithFreshAdmin;
    use RefreshDatabase;

    /** @param array<string,mixed> $overrides */
    private function seedSubmission(array $overrides = []): IntakeSubmission
    {
        return IntakeSubmission::create(array_merge([
            'command' => 'new_activation', 'identifier_type' => 'serial',
            'identifier_value' => 'M1HT12345678', 'holder_name' => 'Ahmad Ali',
            'device_type' => 'mini', 'sender_telegram_id' => '500', 'sender_label' => 'Partner',
            'status' => 'pending',
        ], $overrides));
    }

    public function test_list_filters_by_status(): void
    {
        $this->freshAdmin();
        $this->seedSubmission(['status' => 'pending']);
        $this->seedSubmission(['status' => 'done', 'identifier_value' => 'ut01b8161d-4210921c-99a134e4']);

        $this->getJson('/api/platform/admin/intake/submissions?status=done')
            ->assertOk()->assertJsonCount(1, 'items')
            ->assertJsonPath('items.0.status', 'done');
    }

    public function test_list_includes_approval_status(): void
    {
        $this->freshAdmin();
        $this->seedSubmission(['approval_status' => IntakeSubmission::APPROVAL_PENDING]);

        $this->getJson('/api/platform/admin/intake/submissions')
            ->assertOk()
            ->assertJsonPath('items.0.approval_status', IntakeSubmission::APPROVAL_PENDING);
    }

    public function test_list_includes_approval_actor_names_and_rejection_reason(): void
    {
        $this->freshAdmin();
        $approver = IntakeOperator::create(['user_id' => User::factory()->create(['name' => 'Approver'])->id, 'telegram_id' => '700']);
        $rejecter = IntakeOperator::create(['user_id' => User::factory()->create(['name' => 'Rejecter'])->id, 'telegram_id' => '701']);
        $this->seedSubmission([
            'reference' => 'APPR2345',
            'approval_status' => IntakeSubmission::APPROVAL_APPROVED,
            'approved_by_operator_id' => $approver->id,
            'approved_at' => now(),
        ]);
        $this->seedSubmission([
            'reference' => 'REJE2345',
            'approval_status' => IntakeSubmission::APPROVAL_REJECTED,
            'rejected_by_operator_id' => $rejecter->id,
            'rejected_at' => now(),
            'rejection_reason' => 'بيانات ناقصة',
        ]);

        $this->getJson('/api/platform/admin/intake/submissions?approval_status=rejected')
            ->assertOk()
            ->assertJsonCount(1, 'items')
            ->assertJsonPath('items.0.reference', 'REJE2345')
            ->assertJsonPath('items.0.rejected_by_operator_name', 'Rejecter')
            ->assertJsonPath('items.0.rejection_reason', 'بيانات ناقصة');

        $this->getJson('/api/platform/admin/intake/submissions?approval_status=approved')
            ->assertOk()
            ->assertJsonPath('items.0.approved_by_operator_name', 'Approver');
    }

    public function test_update_status_and_note_records_actor_and_audit(): void
    {
        $admin = $this->freshAdmin();
        $s = $this->seedSubmission(['command' => 'fault']);

        $this->patchJson("/api/platform/admin/intake/submissions/{$s->id}", ['status' => 'done', 'note' => 'تم'])
            ->assertOk()->assertJsonPath('submission.status', 'done');

        $s->refresh();
        $this->assertSame('done', $s->status);
        $this->assertSame('تم', $s->note);
        $this->assertSame($admin->id, $s->status_updated_by_user_id);
        $this->assertNotNull($s->status_updated_at);

        $this->assertDatabaseHas('audit_events', [
            'module' => 'starlink-intake', 'action' => 'intake.submission.status_changed',
        ]);
    }

    public function test_invalid_status_rejected(): void
    {
        $this->freshAdmin();
        $s = $this->seedSubmission();
        $this->patchJson("/api/platform/admin/intake/submissions/{$s->id}", ['status' => 'banana'])
            ->assertStatus(422);
    }

    public function test_admin_can_soft_delete_submission_and_default_list_hides_it(): void
    {
        $this->freshAdmin();
        $submission = $this->seedSubmission(['reference' => 'DELE2345']);

        $this->deleteJson("/api/platform/admin/intake/submissions/{$submission->id}")->assertOk();

        $this->assertSoftDeleted('intake_submissions', ['id' => $submission->id]);
        $this->assertDatabaseHas('audit_events', ['module' => 'starlink-intake', 'action' => 'intake.submission.deleted']);
        $this->getJson('/api/platform/admin/intake/submissions')
            ->assertOk()
            ->assertJsonCount(0, 'items');
    }

    public function test_non_admin_cannot_delete_submission(): void
    {
        $submission = $this->seedSubmission(['reference' => 'NODE2345']);
        $this->freshEmployee();

        $this->deleteJson("/api/platform/admin/intake/submissions/{$submission->id}")->assertStatus(403);
        $this->assertNotSoftDeleted('intake_submissions', ['id' => $submission->id]);
    }

    public function test_submission_delete_requires_fresh_2fa(): void
    {
        $this->freshAdmin();
        $submission = $this->seedSubmission(['reference' => 'FRES2345']);
        $this->withSession(['2fa_verified_at' => time() - 3600]);

        $this->deleteJson("/api/platform/admin/intake/submissions/{$submission->id}")
            ->assertStatus(403)
            ->assertJsonPath('code', '2fa_fresh_required');
        $this->assertNotSoftDeleted('intake_submissions', ['id' => $submission->id]);
    }

    public function test_non_admin_cannot_list(): void
    {
        $this->freshEmployee();
        $this->getJson('/api/platform/admin/intake/submissions')->assertStatus(403);
    }

    public function test_invalid_filter_values_are_rejected(): void
    {
        $this->freshAdmin();
        $this->getJson('/api/platform/admin/intake/submissions?type=huge')->assertStatus(422);
        $this->getJson('/api/platform/admin/intake/submissions?since=15-06-2026')->assertStatus(422);
    }
}
