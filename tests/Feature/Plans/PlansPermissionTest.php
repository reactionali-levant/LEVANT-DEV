<?php

declare(strict_types=1);

namespace Tests\Feature\Plans;

use App\Models\User;
use App\Platform\Audit\AuditEvent;
use App\Platform\Auth\Models\PlatformRole;
use App\Platform\Auth\Services\PlatformPermissionService as P;
use App\Platform\Auth\Services\PlatformRoleService;
use App\Platform\Auth\Services\UserPermissionOverrideService;
use App\Platform\Auth\Support\AccessChangeRefused;
use App\Platform\Auth\Support\PermissionCatalog;
use App\Platform\Auth\Support\PermissionDecision;
use App\Platform\Console\GrantExplicitPermissionCommand;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * `starlink-plans.manage` as a platform permission: an EXPLICIT_ONLY,
 * money-shaped key that NO role (admin included) carries, `billing` never uses,
 * and that is granted, revoked and audited through the ordinary flows. This
 * pins the key's TIER — the repo has shipped a regression (an integration merge
 * dropped a key from EXPLICIT_ONLY), and the per-key refusal test alone would
 * not catch a move into mere role-assignability.
 */
final class PlansPermissionTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = P::PLANS_MANAGE;

    private const MIGRATION = 'database/migrations/2026_10_27_000001_add_plans_manage_permission.php';

    public function test_it_is_a_known_named_only_key(): void
    {
        $permissions = app(P::class);

        $this->assertSame('starlink-plans.manage', self::KEY);
        $this->assertTrue($permissions->isKnown(self::KEY));
        $this->assertTrue($permissions->isExplicitOnly(self::KEY));
        $this->assertContains(self::KEY, $permissions->explicitPermissionKeys());
        $this->assertTrue($permissions->isOverridable(self::KEY));
        $this->assertFalse($permissions->isRoleAssignable(self::KEY));
        $this->assertFalse($permissions->isBillingAllowed(self::KEY));
    }

    public function test_the_catalog_lists_it_once(): void
    {
        $known = app(P::class)->knownKeys();

        $this->assertSame(1, count(array_keys($known, self::KEY, true)), 'key listed in KNOWN more than once');
        $this->assertSame(1, count(array_keys(app(P::class)->explicitPermissionKeys(), self::KEY, true)));
    }

    public function test_the_access_page_shows_it_under_the_plans_group(): void
    {
        $plans = collect(app(PermissionCatalog::class)->grouped())->firstWhere('key', 'plans');
        $this->assertNotNull($plans, 'the plans group is missing from the access page');
        $entry = collect($plans['permissions'])->firstWhere('key', self::KEY);
        $this->assertNotNull($entry);
        $this->assertTrue($entry['explicit_only']);
        $this->assertFalse($entry['billing_allowed']);
    }

    public function test_no_role_carries_it_and_none_can_be_given_it(): void
    {
        // Seeded to nobody: no role row, no user row.
        $this->assertSame(0, DB::table('platform_role_permissions as rp')
            ->join('platform_permissions as p', 'p.id', '=', 'rp.permission_id')
            ->where('p.key', self::KEY)->count());
        $this->assertSame(0, DB::table('platform_user_permissions as up')
            ->join('platform_permissions as p', 'p.id', '=', 'up.permission_id')
            ->where('p.key', self::KEY)->count());

        foreach ([User::ROLE_ADMIN, User::ROLE_EMPLOYEE, User::ROLE_FINANCE, User::ROLE_SENDER] as $role) {
            $this->assertFalse(app(P::class)->allows($this->person($role), self::KEY), "{$role} holds it by default");
        }

        // The role editor refuses to bundle it into a role. (The account-scope
        // default is not a permission and is filtered out so the explicit-only
        // rung is the one reached.)
        $employeeRole = PlatformRole::query()->where('key', User::ROLE_EMPLOYEE)->firstOrFail();
        $payload = array_values(array_filter(
            app(P::class)->roleKeys(User::ROLE_EMPLOYEE),
            fn (string $k): bool => $k !== P::SCOPE_DEFAULT_KEY,
        ));
        try {
            app(PlatformRoleService::class)->syncPermissions($this->manager(), User::ROLE_EMPLOYEE, (int) $employeeRole->lock_version, [
                ...$payload, self::KEY,
            ]);
            $this->fail('a role was given an explicit-only key');
        } catch (AccessChangeRefused $refused) {
            $this->assertSame('explicit_only_not_role_assignable', $refused->errorCode);
        }

        // A role row written by hand still confers nothing — decide() never reads
        // the role table for an EXPLICIT_ONLY key.
        $id = DB::table('platform_permissions')->where('key', self::KEY)->value('id');
        DB::table('platform_role_permissions')->insert(['role' => User::ROLE_EMPLOYEE, 'permission_id' => $id]);
        $this->assertFalse(app(P::class)->allows($this->person(User::ROLE_EMPLOYEE, 'emp-two@plans.test'), self::KEY));
        $this->assertSame(
            PermissionDecision::SOURCE_NAMED_ONLY,
            app(P::class)->explain($this->person(User::ROLE_EMPLOYEE, 'emp-three@plans.test'), self::KEY)->source,
        );
    }

    public function test_billing_can_never_use_it(): void
    {
        $billing = $this->person(User::ROLE_BILLING);
        app(P::class)->grantExplicitPermission($this->manager(), $billing, self::KEY);

        $this->assertFalse(app(P::class)->allows($billing->fresh(), self::KEY));
        $this->assertFalse(app(P::class)->hasExplicitPermission($billing->fresh(), self::KEY));

        try {
            app(UserPermissionOverrideService::class)->set($this->manager(), $this->person(User::ROLE_BILLING, 'billing-two@plans.test'), self::KEY, P::EFFECT_ALLOW);
            $this->fail('the access page granted it to billing');
        } catch (AccessChangeRefused $refused) {
            $this->assertSame('billing_role_restricted', $refused->errorCode);
        }
    }

    public function test_a_grant_and_a_revoke_take_effect_and_are_audited(): void
    {
        $person = $this->person(User::ROLE_EMPLOYEE);
        $manager = $this->manager();

        app(P::class)->grantExplicitPermission($manager, $person, self::KEY);
        $this->assertTrue(app(P::class)->allows($person->fresh(), self::KEY));
        app(P::class)->revokeExplicitPermission($manager, $person, self::KEY);
        $this->assertFalse(app(P::class)->allows($person->fresh(), self::KEY));

        foreach (['platform.permission.granted', 'platform.permission.revoked'] as $action) {
            $row = AuditEvent::query()->where('action', $action)->latest('id')->firstOrFail();
            $this->assertSame([self::KEY, $person->id], [$row->metadata['permission'] ?? null, $row->metadata['target_user_id'] ?? null]);
        }
    }

    public function test_the_access_page_never_writes_a_deny(): void
    {
        $person = $this->person(User::ROLE_EMPLOYEE);
        $overrides = app(UserPermissionOverrideService::class);

        $overrides->set($this->manager(), $person, self::KEY, P::EFFECT_ALLOW);
        $this->assertTrue(app(P::class)->allows($person->fresh(), self::KEY));
        $overrides->set($this->manager(), $person, self::KEY, UserPermissionOverrideService::STATE_INHERIT);
        $this->assertFalse(app(P::class)->allows($person->fresh(), self::KEY));

        try {
            $overrides->set($this->manager(), $person, self::KEY, P::EFFECT_DENY);
            $this->fail('a deny was written for an explicit-only key');
        } catch (AccessChangeRefused $refused) {
            $this->assertSame('explicit_only_has_no_deny', $refused->errorCode);
        }
    }

    public function test_a_disabled_holder_holds_nothing(): void
    {
        $person = $this->person(User::ROLE_EMPLOYEE);
        app(P::class)->grantExplicitPermission($this->manager(), $person, self::KEY);
        $person->forceFill(['disabled_at' => now()])->save();

        $this->assertFalse(app(P::class)->allows($person->fresh(), self::KEY));
    }

    public function test_the_migration_is_idempotent_and_rollback_removes_only_this_key(): void
    {
        $migration = $this->migration();
        $person = $this->person(User::ROLE_EMPLOYEE);
        app(P::class)->grantExplicitPermission($this->manager(), $person, self::KEY);

        $otherKeys = DB::table('platform_permissions')->where('key', '<>', self::KEY)->count();
        $migration->up(); // re-run: insertOrIgnore changes nothing
        $this->assertSame($otherKeys, DB::table('platform_permissions')->where('key', '<>', self::KEY)->count());
        $this->assertSame(1, DB::table('platform_permissions')->where('key', self::KEY)->count());

        $migration->down();
        $this->assertSame(0, DB::table('platform_permissions')->where('key', self::KEY)->count());
        $this->assertSame($otherKeys, DB::table('platform_permissions')->where('key', '<>', self::KEY)->count(), 'rollback removed another key');
    }

    private function migration(): Migration
    {
        return require base_path(self::MIGRATION);
    }

    private function person(string $role, ?string $email = null): User
    {
        $user = User::factory()->create(['email' => $email ?? $role.'@plans.test']);
        $user->forceFill(['role' => $role, 'is_admin' => $role === User::ROLE_ADMIN])->save();

        return $user->fresh();
    }

    private function manager(): User
    {
        $manager = User::query()->where('email', 'manager@plans.test')->first();
        if ($manager !== null) {
            return $manager;
        }
        $manager = $this->person(User::ROLE_ADMIN, 'manager@plans.test');
        app(P::class)->bootstrapGrant($manager, P::PERMISSIONS_MANAGE, app(GrantExplicitPermissionCommand::class));

        return $manager->fresh();
    }
}
