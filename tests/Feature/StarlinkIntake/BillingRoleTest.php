<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Auth\Services\UserRoleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\TestCase;

final class BillingRoleTest extends TestCase
{
    use InteractsWithFreshAdmin;
    use RefreshDatabase;

    public function test_fresh_admin_can_assign_billing_without_granting_admin(): void
    {
        $this->freshAdmin();
        $employee = User::factory()->create();

        $this->withHeaders(['Referer' => 'http://localhost/'])
            ->patchJson("/api/platform/admin/users/{$employee->id}", ['role' => User::ROLE_BILLING])
            ->assertOk()
            ->assertJsonPath('user.role', User::ROLE_BILLING)
            ->assertJsonPath('user.is_admin', false);

        $billing = $employee->fresh();
        $this->assertSame(User::ROLE_BILLING, $billing->role);
        $this->assertFalse($billing->isAdmin());
        $this->assertTrue(app(PlatformPermissionService::class)->allows($billing, PlatformPermissionService::ACTIVATIONS_PROCESS));
        $this->assertDatabaseHas('audit_events', ['action' => 'user.role.changed', 'result' => 'success']);
    }

    public function test_role_service_rejects_non_admin_without_http_middleware(): void
    {
        $actor = User::factory()->create();
        $target = User::factory()->create();

        try {
            app(UserRoleService::class)->changeByAdmin($actor, $target, User::ROLE_BILLING);
            $this->fail('Expected service authorization failure.');
        } catch (InvalidArgumentException $e) {
            $this->assertSame('forbidden', $e->getMessage());
        }

        $this->assertSame(User::ROLE_EMPLOYEE, $target->fresh()->role);
        $this->assertDatabaseHas('audit_events', ['action' => 'user.role.change_denied', 'result' => 'denied']);
    }

    public function test_billing_role_change_requires_fresh_two_factor(): void
    {
        $this->freshAdmin();
        $employee = User::factory()->create();
        $this->withSession(['2fa_verified_at' => now()->subMinutes(20)->timestamp]);

        $this->withHeaders(['Referer' => 'http://localhost/'])
            ->patchJson("/api/platform/admin/users/{$employee->id}", ['role' => User::ROLE_BILLING])
            ->assertForbidden();

        $this->assertSame(User::ROLE_EMPLOYEE, $employee->fresh()->role);
    }
}
