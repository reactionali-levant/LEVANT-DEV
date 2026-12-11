<?php

declare(strict_types=1);

namespace Tests\Feature\Platform\AccessControl;

use App\Models\User;
use App\Platform\Audit\AuditEvent;
use App\Platform\Auth\Models\PlatformRole;
use App\Platform\Auth\Services\PlatformPermissionService as P;
use App\Platform\Auth\Services\PlatformRoleService;
use App\Platform\Auth\Services\UserPermissionOverrideService;
use App\Platform\Auth\Support\AccessChangeRefused;
use App\Platform\Auth\Support\PermissionCatalog;
use App\Platform\Console\GrantExplicitPermissionCommand;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * `starlink-intake.requests.submit-anywhere` as a platform permission: a
 * named-person exception that no role carries, `billing` never uses, and
 * that is granted, revoked and audited through the ordinary flows.
 */
final class SubmitAnywherePermissionTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = P::INTAKE_REQUESTS_SUBMIT_ANYWHERE;

    private const MIGRATION = 'database/migrations/2026_10_18_000001_add_intake_submit_anywhere_permission.php';

    public function test_it_is_a_known_named_only_key(): void
    {
        $permissions = app(P::class);

        $this->assertSame('starlink-intake.requests.submit-anywhere', self::KEY);
        $this->assertTrue($permissions->isKnown(self::KEY));
        $this->assertTrue($permissions->isExplicitOnly(self::KEY));
        $this->assertContains(self::KEY, $permissions->explicitPermissionKeys());
        $this->assertTrue($permissions->isOverridable(self::KEY));
        $this->assertFalse($permissions->isRoleAssignable(self::KEY));
        $this->assertFalse($permissions->isBillingAllowed(self::KEY));
    }

    /**
     * Exactly one catalog entry. The 2026-10-19 integration merge listed it in
     * KNOWN twice and dropped it from EXPLICIT_ONLY — the role editor would
     * then have accepted it and every named grant refused it.
     */
    public function test_the_catalog_lists_it_once(): void
    {
        $known = app(P::class)->knownKeys();

        $this->assertSame(1, count(array_keys($known, self::KEY, true)));
        $this->assertSame(1, count(array_keys(app(P::class)->explicitPermissionKeys(), self::KEY, true)));
        $this->assertSame([], array_values(array_diff_assoc($known, array_unique($known))), 'a key is listed in KNOWN twice');
    }

    public function test_the_access_page_shows_it_by_its_narrow_name(): void
    {
        $entry = collect(app(PermissionCatalog::class)->grouped())
            ->firstWhere('key', 'intake')['permissions'];
        $entry = collect($entry)->firstWhere('key', self::KEY);

        $this->assertSame('إرسال الطلبات إلى جميع التصنيفات', $entry['label']);
        $this->assertStringContainsString('لا يمنحه عرض الحسابات', $entry['description']);
        $this->assertTrue($entry['explicit_only']);
        $this->assertFalse($entry['billing_allowed']);
    }

    public function test_no_role_carries_it_and_none_can_be_given_it(): void
    {
        $roleRows = DB::table('platform_role_permissions as rp')
            ->join('platform_permissions as p', 'p.id', '=', 'rp.permission_id')
            ->where('p.key', self::KEY)
            ->count();
        $this->assertSame(0, $roleRows);
        $this->assertSame(0, DB::table('platform_user_permissions as up')
            ->join('platform_permissions as p', 'p.id', '=', 'up.permission_id')->where('p.key', self::KEY)->count());

        foreach ([User::ROLE_ADMIN, User::ROLE_EMPLOYEE, User::ROLE_SENDER, User::ROLE_CLASSIFICATION_SUPERVISOR] as $role) {
            $this->assertFalse(app(P::class)->allows($this->person($role), self::KEY), "{$role} holds it by default");
        }

        // The role editor refuses it.
        $sender = PlatformRole::query()->where('key', User::ROLE_SENDER)->firstOrFail();
        try {
            app(PlatformRoleService::class)->syncPermissions($this->manager(), User::ROLE_SENDER, (int) $sender->lock_version, [
                ...app(P::class)->roleKeys(User::ROLE_SENDER), self::KEY,
            ]);
            $this->fail('a role was given an explicit-only key');
        } catch (AccessChangeRefused $refused) {
            $this->assertSame('explicit_only_not_role_assignable', $refused->errorCode);
        }

        // And a role row written by hand means nothing.
        $id = DB::table('platform_permissions')->where('key', self::KEY)->value('id');
        DB::table('platform_role_permissions')->insert(['role' => User::ROLE_SENDER, 'permission_id' => $id]);
        $this->assertFalse(app(P::class)->allows($this->person(User::ROLE_SENDER, 'sender-two@anywhere.test'), self::KEY));
    }

    public function test_billing_can_never_use_it(): void
    {
        $billing = $this->person(User::ROLE_BILLING);

        app(P::class)->grantExplicitPermission($this->manager(), $billing, self::KEY);

        $this->assertFalse(app(P::class)->allows($billing->fresh(), self::KEY));
        $this->assertFalse(app(P::class)->hasExplicitPermission($billing->fresh(), self::KEY));
        // The access page will not even write it.
        $other = $this->person(User::ROLE_BILLING, 'billing-two@anywhere.test');
        try {
            app(UserPermissionOverrideService::class)->set($this->manager(), $other, self::KEY, P::EFFECT_ALLOW);
            $this->fail('the access page granted it to billing');
        } catch (AccessChangeRefused $refused) {
            $this->assertSame('billing_role_restricted', $refused->errorCode);
        }
    }

    public function test_a_grant_and_a_revoke_take_effect_at_once_and_are_audited(): void
    {
        $sender = $this->person(User::ROLE_SENDER);
        $manager = $this->manager();

        app(P::class)->grantExplicitPermission($manager, $sender, self::KEY);
        $this->assertTrue(app(P::class)->allows($sender->fresh(), self::KEY));
        app(P::class)->revokeExplicitPermission($manager, $sender, self::KEY);
        $this->assertFalse(app(P::class)->allows($sender->fresh(), self::KEY));

        foreach (['platform.permission.granted', 'platform.permission.revoked'] as $action) {
            $row = AuditEvent::query()->where('action', $action)->latest('id')->firstOrFail();
            $this->assertSame([self::KEY, $sender->id], [$row->metadata['permission'] ?? null, $row->metadata['target_user_id'] ?? null]);
        }
    }

    public function test_the_access_page_allows_it_by_name_and_never_writes_a_deny(): void
    {
        $sender = $this->person(User::ROLE_SENDER);
        $overrides = app(UserPermissionOverrideService::class);

        $overrides->set($this->manager(), $sender, self::KEY, P::EFFECT_ALLOW);
        $this->assertTrue(app(P::class)->allows($sender->fresh(), self::KEY));
        $overrides->set($this->manager(), $sender, self::KEY, UserPermissionOverrideService::STATE_INHERIT);
        $this->assertFalse(app(P::class)->allows($sender->fresh(), self::KEY));

        try {
            $overrides->set($this->manager(), $sender, self::KEY, P::EFFECT_DENY);
            $this->fail('a deny was written for an explicit-only key');
        } catch (AccessChangeRefused $refused) {
            $this->assertSame('explicit_only_has_no_deny', $refused->errorCode);
        }
    }

    public function test_a_disabled_holder_holds_nothing(): void
    {
        $sender = $this->person(User::ROLE_SENDER);
        app(P::class)->grantExplicitPermission($this->manager(), $sender, self::KEY);
        $sender->forceFill(['disabled_at' => now()])->save();

        $this->assertFalse(app(P::class)->allows($sender->fresh(), self::KEY));
    }

    // ---- the migration ----------------------------------------------------------------------

    public function test_the_migration_is_idempotent_and_its_rollback_removes_only_this_key(): void
    {
        $migration = $this->migration();
        $sender = $this->person(User::ROLE_SENDER);
        app(P::class)->grantExplicitPermission($this->manager(), $sender, self::KEY);
        $otherKeys = DB::table('platform_permissions')->where('key', '<>', self::KEY)->count();
        $otherGrants = DB::table('platform_user_permissions as up')
            ->join('platform_permissions as p', 'p.id', '=', 'up.permission_id')->where('p.key', '<>', self::KEY)->count();
        $roleGrants = DB::table('platform_role_permissions')->count();
        $this->assertGreaterThan(0, $otherGrants, 'the control needs another grant to survive');

        // Run again on a database that already holds it: nothing changes.
        $migration->up();
        $this->assertSame(1, DB::table('platform_permissions')->where('key', self::KEY)->count());
        $this->assertSame($roleGrants, DB::table('platform_role_permissions')->count(), 'the migration granted a role');

        $migration->down();
        $this->assertSame(0, DB::table('platform_permissions')->where('key', self::KEY)->count());
        $this->assertFalse(app(P::class)->allows($sender->fresh(), self::KEY));
        $this->assertSame($otherKeys, DB::table('platform_permissions')->count());
        $this->assertSame($otherGrants, DB::table('platform_user_permissions')->count());
        $this->assertSame($roleGrants, DB::table('platform_role_permissions')->count());
        // Rolled back twice: still nothing to do.
        $migration->down();

        // Upgraded again: the key, and no grant to anybody.
        $migration->up();
        $this->assertSame(1, DB::table('platform_permissions')->where('key', self::KEY)->count());
        $this->assertSame(0, DB::table('platform_user_permissions as up')
            ->join('platform_permissions as p', 'p.id', '=', 'up.permission_id')->where('p.key', self::KEY)->count());
    }

    private function migration(): Migration
    {
        return require base_path(self::MIGRATION);
    }

    private function person(string $role, ?string $email = null): User
    {
        $user = User::factory()->create(['email' => $email ?? $role.'@anywhere.test']);
        $user->forceFill(['role' => $role, 'is_admin' => $role === User::ROLE_ADMIN])->save();

        return $user->fresh();
    }

    private function manager(): User
    {
        $manager = User::query()->where('email', 'manager@anywhere.test')->first();
        if ($manager !== null) {
            return $manager;
        }
        $manager = $this->person(User::ROLE_ADMIN, 'manager@anywhere.test');
        app(P::class)->bootstrapGrant($manager, P::PERMISSIONS_MANAGE, app(GrantExplicitPermissionCommand::class));

        return $manager->fresh();
    }
}
