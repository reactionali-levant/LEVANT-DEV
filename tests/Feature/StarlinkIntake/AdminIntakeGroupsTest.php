<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Modules\StarlinkIntake\Models\IntakeGroup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class AdminIntakeGroupsTest extends TestCase
{
    use InteractsWithFreshAdmin;
    use RefreshDatabase;

    public function test_admin_can_list_groups(): void
    {
        $this->freshAdmin();
        IntakeGroup::create(['name' => 'مجموعة', 'telegram_chat_id' => '-1001']);

        $this->getJson('/api/platform/admin/intake/groups')
            ->assertOk()
            ->assertJsonPath('groups.0.name', 'مجموعة')
            ->assertJsonPath('groups.0.telegram_chat_id', '-1001');
    }

    public function test_admin_can_create_group_with_valid_config_and_audit(): void
    {
        $this->freshAdmin();

        $this->postJson('/api/platform/admin/intake/groups', [
            'name' => 'مجموعة الجنوب',
            'telegram_chat_id' => '-1001234567890',
            'thread_new_activation' => 10,
            'thread_fault' => 20,
            'thread_password_change' => 30,
            'thread_violations' => 40,
        ])->assertCreated()
            ->assertJsonPath('group.name', 'مجموعة الجنوب')
            ->assertJsonPath('group.thread_fault', 20)
            ->assertJsonPath('group.is_active', true);

        $this->assertDatabaseHas('intake_groups', ['name' => 'مجموعة الجنوب', 'telegram_chat_id' => '-1001234567890']);
        $this->assertDatabaseHas('audit_events', ['module' => 'starlink-intake', 'action' => 'intake.group.created']);
    }

    public function test_admin_can_update_group_and_audit(): void
    {
        $this->freshAdmin();
        $group = IntakeGroup::create(['name' => 'قديمة', 'telegram_chat_id' => '-1001']);

        $this->patchJson("/api/platform/admin/intake/groups/{$group->id}", [
            'name' => 'جديدة',
            'thread_fault' => 55,
            'is_active' => false,
        ])->assertOk()
            ->assertJsonPath('group.name', 'جديدة')
            ->assertJsonPath('group.thread_fault', 55)
            ->assertJsonPath('group.is_active', false);

        $this->assertDatabaseHas('audit_events', ['module' => 'starlink-intake', 'action' => 'intake.group.updated']);
    }

    public function test_admin_can_disable_group_without_deleting_it_and_audit(): void
    {
        $this->freshAdmin();
        $group = IntakeGroup::create(['name' => 'مجموعة', 'telegram_chat_id' => '-1001', 'is_active' => true]);

        $this->deleteJson("/api/platform/admin/intake/groups/{$group->id}")
            ->assertOk()
            ->assertJsonPath('group.is_active', false);

        $this->assertDatabaseHas('intake_groups', ['id' => $group->id, 'is_active' => false]);
        $this->assertDatabaseHas('audit_events', ['module' => 'starlink-intake', 'action' => 'intake.group.disabled']);
    }

    public function test_non_admin_cannot_access_groups_endpoint(): void
    {
        $this->freshEmployee();

        $this->getJson('/api/platform/admin/intake/groups')->assertStatus(403);
    }

    public function test_group_write_requires_fresh_2fa(): void
    {
        $this->freshAdmin();
        $this->withSession(['2fa_verified_at' => time() - 3600]);

        $this->postJson('/api/platform/admin/intake/groups', [
            'name' => 'مجموعة',
            'telegram_chat_id' => '-1001',
        ])->assertStatus(403)
            ->assertJsonPath('code', '2fa_fresh_required');
    }

    public function test_invalid_telegram_chat_id_rejected(): void
    {
        $this->freshAdmin();

        $this->postJson('/api/platform/admin/intake/groups', [
            'name' => 'مجموعة',
            'telegram_chat_id' => 'abc',
        ])->assertStatus(422);
    }
}
