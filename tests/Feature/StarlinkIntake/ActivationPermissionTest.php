<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Platform\Auth\Services\PlatformPermissionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class ActivationPermissionTest extends TestCase
{
    use RefreshDatabase;

    public function test_billing_has_narrow_activation_permissions(): void
    {
        $billing = User::factory()->create();
        $billing->forceFill(['role' => User::ROLE_BILLING, 'is_admin' => false])->save();
        $permissions = app(PlatformPermissionService::class);

        $this->assertTrue($permissions->allows($billing, PlatformPermissionService::ACTIVATIONS_VIEW));
        $this->assertTrue($permissions->allows($billing, PlatformPermissionService::ACTIVATIONS_PROCESS));
        $this->assertFalse($billing->isAdmin());
    }

    public function test_admin_can_view_but_cannot_process_telegram_activation_by_default(): void
    {
        $admin = User::factory()->admin()->create();
        $permissions = app(PlatformPermissionService::class);

        $this->assertTrue($permissions->allows($admin, PlatformPermissionService::ACTIVATIONS_VIEW));
        $this->assertFalse($permissions->allows($admin, PlatformPermissionService::ACTIVATIONS_PROCESS));
    }

    public function test_employee_and_disabled_billing_fail_closed(): void
    {
        $employee = User::factory()->create();
        $billing = User::factory()->create();
        $billing->forceFill(['role' => User::ROLE_BILLING, 'disabled_at' => now()])->save();
        $permissions = app(PlatformPermissionService::class);

        $this->assertFalse($permissions->allows($employee, PlatformPermissionService::ACTIVATIONS_VIEW));
        $this->assertFalse($permissions->allows($billing, PlatformPermissionService::ACTIVATIONS_PROCESS));
        $this->assertFalse($permissions->allows($billing, 'unknown.permission'));
    }
}
