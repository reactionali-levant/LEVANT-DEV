<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Console\GrantExplicitPermissionCommand;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use InvalidArgumentException;
use Tests\TestCase;

final class ExplicitPermissionGrantTest extends TestCase
{
    use RefreshDatabase;

    public function test_existing_role_permissions_continue_and_sensitive_permissions_are_explicit_only(): void
    {
        $billing = User::factory()->create(['role' => User::ROLE_BILLING, 'is_admin' => false]);
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_admin' => true]);
        $permissions = app(PlatformPermissionService::class);

        $this->assertTrue($permissions->allows($billing, PlatformPermissionService::ACTIVATIONS_PROCESS));
        $this->assertTrue($permissions->allows($admin, PlatformPermissionService::ACTIVATIONS_VIEW));
        $this->assertTrue($permissions->allows($admin, PlatformPermissionService::ACCOUNTS_VIEW));
        $this->assertFalse($permissions->allows($admin, PlatformPermissionService::ACTIVATIONS_RECOVER));
        $this->assertFalse($permissions->allows($admin, PlatformPermissionService::ACCOUNTS_IMPORT));
    }

    public function test_bootstrap_and_managed_grants_are_explicit_idempotent_and_canonical(): void
    {
        $manager = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_admin' => true]);
        $target = User::factory()->create();
        $permissions = app(PlatformPermissionService::class);
        $permissions->bootstrapGrant($manager, PlatformPermissionService::PERMISSIONS_MANAGE, new GrantExplicitPermissionCommand);

        $first = $permissions->grantExplicitPermission($manager, $target, PlatformPermissionService::ACTIVATIONS_RECOVER);
        $second = $permissions->grantExplicitPermission($manager, $target, PlatformPermissionService::ACTIVATIONS_RECOVER);

        $this->assertSame($first->id, $second->id);
        $this->assertTrue($permissions->hasExplicitPermission($target->fresh(), PlatformPermissionService::ACTIVATIONS_RECOVER));
        $this->assertSame(1, $target->fresh()->getConnection()->table('platform_user_permissions')
            ->where('user_id', $target->id)->count());
        $this->assertTrue($permissions->revokeExplicitPermission($manager, $target, PlatformPermissionService::ACTIVATIONS_RECOVER));
        $this->assertFalse($permissions->revokeExplicitPermission($manager, $target, PlatformPermissionService::ACTIVATIONS_RECOVER));
        $this->assertFalse($permissions->hasExplicitPermission($target->fresh(), PlatformPermissionService::ACTIVATIONS_RECOVER));
    }

    public function test_self_grant_disabled_actor_and_role_only_manager_are_denied(): void
    {
        $permissions = app(PlatformPermissionService::class);
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_admin' => true]);
        $target = User::factory()->create();

        foreach ([[$admin, $target], [$admin, $admin]] as [$actor, $subject]) {
            try {
                $permissions->grantExplicitPermission($actor, $subject, PlatformPermissionService::ACTIVATIONS_RECOVER);
                $this->fail('Expected explicit grant denial.');
            } catch (InvalidArgumentException $e) {
                $this->assertSame('permission_denied', $e->getMessage());
            }
        }

        $permissions->bootstrapGrant($admin, PlatformPermissionService::PERMISSIONS_MANAGE, new GrantExplicitPermissionCommand);
        $admin->forceFill(['disabled_at' => now()])->save();
        $this->expectException(InvalidArgumentException::class);
        $permissions->grantExplicitPermission($admin, $target, PlatformPermissionService::ACTIVATIONS_RECOVER);
    }

    public function test_bootstrap_grant_requires_the_registered_console_command_type(): void
    {
        $method = new \ReflectionMethod(PlatformPermissionService::class, 'bootstrapGrant');
        $type = $method->getParameters()[2]->getType();
        $this->assertInstanceOf(\ReflectionNamedType::class, $type);
        $this->assertSame(GrantExplicitPermissionCommand::class, $type->getName());
        foreach (Route::getRoutes() as $route) {
            $this->assertStringNotContainsString('bootstrapGrant', (string) $route->getActionName());
        }
    }

    public function test_bootstrap_command_requires_known_exact_target_and_grants_without_wildcards(): void
    {
        $user = User::factory()->create(['email' => 'ops@example.test']);

        $this->artisan('platform:grant-explicit-permission', [
            'target' => 'ops@example.test',
            'permission' => PlatformPermissionService::ACTIVATIONS_RECOVER,
            '--force' => true,
        ])->assertSuccessful();
        $this->assertTrue(app(PlatformPermissionService::class)
            ->hasExplicitPermission($user, PlatformPermissionService::ACTIVATIONS_RECOVER));

        $this->artisan('platform:grant-explicit-permission', [
            'target' => 'ops*@example.test', 'permission' => PlatformPermissionService::ACTIVATIONS_RECOVER, '--force' => true,
        ])->assertFailed();
        $this->artisan('platform:grant-explicit-permission', [
            'target' => (string) $user->id, 'permission' => '*', '--force' => true,
        ])->assertFailed();
    }
}
