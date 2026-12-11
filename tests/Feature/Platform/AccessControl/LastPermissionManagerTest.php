<?php

declare(strict_types=1);

namespace Tests\Feature\Platform\AccessControl;

use App\Models\User;
use App\Platform\Auth\Services\PlatformPermissionService as P;

/**
 * The access-control system cannot remove its own last manager.
 *
 * `platform.permissions.manage` is held by name and cannot be revoked by its
 * holder, so disabling is the one ordinary way to lose the last one. An
 * administrator who does not hold the key can still disable people — which is
 * exactly the actor this has to stop.
 */
final class LastPermissionManagerTest extends AccessControlTestCase
{
    public function test_the_last_active_manager_cannot_be_disabled(): void
    {
        $onlyManager = $this->manager();
        $this->login($this->user(User::ROLE_ADMIN));

        $this->postJson('/api/platform/admin/users/'.$onlyManager->id.'/disable')
            ->assertStatus(409)
            ->assertJsonPath('code', 'last_permission_manager');

        $this->assertNull($onlyManager->fresh()->disabled_at);
        $this->assertDatabaseHas('audit_events', ['action' => 'user.disable_denied', 'result' => 'denied']);
    }

    public function test_a_manager_can_be_disabled_while_another_one_remains(): void
    {
        $first = $this->manager();
        $this->manager();
        $this->login($this->user(User::ROLE_ADMIN));

        $this->postJson('/api/platform/admin/users/'.$first->id.'/disable')->assertOk();

        $this->assertNotNull($first->fresh()->disabled_at);
    }

    public function test_a_disabled_holder_does_not_count_as_the_one_who_remains(): void
    {
        $active = $this->manager();
        $dormant = $this->manager();
        $dormant->forceFill(['disabled_at' => now()])->save();
        $this->login($this->user(User::ROLE_ADMIN));

        $this->postJson('/api/platform/admin/users/'.$active->id.'/disable')
            ->assertStatus(409)->assertJsonPath('code', 'last_permission_manager');
    }

    public function test_somebody_who_is_not_a_manager_is_disabled_as_before(): void
    {
        $this->manager();
        $employee = $this->user(User::ROLE_EMPLOYEE);
        $this->login($this->user(User::ROLE_ADMIN));

        $this->postJson('/api/platform/admin/users/'.$employee->id.'/disable')->assertOk();

        $this->assertNotNull($employee->fresh()->disabled_at);
    }

    public function test_a_manager_cannot_strip_their_own_key(): void
    {
        $manager = $this->manager();

        $this->expectException(\InvalidArgumentException::class);
        app(P::class)->revokeExplicitPermission($manager, $manager, P::PERMISSIONS_MANAGE);
    }
}
