<?php

declare(strict_types=1);

namespace Tests\Feature\Platform\AccessControl;

use App\Models\User;
use App\Platform\Auth\Models\PlatformRole;
use App\Platform\Auth\Services\PlatformPermissionService as P;
use Illuminate\Support\Facades\DB;

/**
 * «الأدوار» over HTTP: who may edit a role, what a role may never carry, and
 * what deactivating and deleting one mean.
 */
final class RoleManagementApiTest extends AccessControlTestCase
{
    private const BASE = '/api/platform/admin/access';

    // ---- the shipped roles -----------------------------------------------------

    public function test_the_six_shipped_roles_are_system_roles_and_nobody_changed_role(): void
    {
        $employee = $this->user(User::ROLE_EMPLOYEE);

        $keys = PlatformRole::query()->where('is_system', true)->orderBy('key')->pluck('key')->all();
        $this->assertSame(['admin', 'billing', 'classification_supervisor', 'employee', 'finance', 'sender'], $keys);
        $this->assertSame('موظّف', PlatformRole::query()->where('key', 'employee')->value('name'));
        $this->assertSame(User::ROLE_EMPLOYEE, $employee->fresh()->role);
    }

    public function test_existing_role_behaviour_is_preserved(): void
    {
        $admin = $this->user(User::ROLE_ADMIN);
        $employee = $this->user(User::ROLE_EMPLOYEE);
        $billing = $this->user(User::ROLE_BILLING);

        $this->assertTrue($this->allows($employee, P::ACCOUNTS_UPDATE));
        $this->assertTrue($this->allows($admin, P::ACCOUNTS_SENSITIVE_VIEW), 'admin keeps the sensitive columns');
        $this->assertFalse($this->allows($employee, P::ACCOUNTS_SENSITIVE_VIEW), 'employee still does not');
        $this->assertFalse($this->allows($employee, P::PERMISSIONS_MANAGE), 'no role confers permission management');
        $this->assertFalse($this->allows($billing, P::ACCOUNTS_VIEW));
        $this->assertSame(['101', '102', '201', '202'], $this->visibleNumbers($employee), 'employee still sees the estate');
        $this->assertSame(['101', '102', '201', '202'], $this->visibleNumbers($admin));
        $this->assertSame([], $this->visibleNumbers($billing));
    }

    // ---- who may -----------------------------------------------------------------

    public function test_a_manager_creates_a_custom_role_and_it_is_audited(): void
    {
        $this->login($this->manager());

        $this->postJson(self::BASE.'/roles', [
            'key' => 'data_entry',
            'name' => 'إدخال البيانات',
            'description' => 'فريق إدخال البيانات',
            'account_scope_default' => 'restricted',
        ])->assertCreated()
            ->assertJsonPath('role.key', 'data_entry')
            ->assertJsonPath('role.is_system', false)
            ->assertJsonPath('role.account_scope_default', 'restricted')
            ->assertJsonPath('role.version', 1);

        $this->assertDatabaseHas('platform_roles', ['key' => 'data_entry', 'is_active' => true]);
        $this->assertDatabaseHas('audit_events', ['action' => 'platform.role.created', 'result' => 'success']);
    }

    public function test_an_administrator_without_the_named_key_can_read_but_not_edit(): void
    {
        $this->login($this->user(User::ROLE_ADMIN));

        $this->getJson(self::BASE.'/roles')->assertOk()->assertJsonPath('can_manage', false);
        $this->postJson(self::BASE.'/roles', [
            'key' => 'sneaky', 'name' => 'Sneaky', 'account_scope_default' => 'all',
        ])->assertForbidden()->assertJsonPath('code', 'permission_denied');

        $this->assertDatabaseMissing('platform_roles', ['key' => 'sneaky']);
        $this->assertDatabaseHas('audit_events', ['action' => 'platform.role.change_denied', 'result' => 'denied']);
    }

    public function test_a_non_administrator_holding_the_key_is_stopped_at_the_route(): void
    {
        $employee = $this->user(User::ROLE_EMPLOYEE);
        $this->grantNamed($employee, P::PERMISSIONS_MANAGE);
        $this->login($employee);

        $this->getJson(self::BASE.'/roles')->assertForbidden();
        $this->postJson(self::BASE.'/roles', ['key' => 'x_role', 'name' => 'X', 'account_scope_default' => 'all'])
            ->assertForbidden();
    }

    public function test_a_stale_second_factor_is_refused_on_writes(): void
    {
        $this->login($this->manager());
        $this->withSession(['2fa_verified_at' => time() - 3600]);

        $this->postJson(self::BASE.'/roles', ['key' => 'late_role', 'name' => 'متأخر', 'account_scope_default' => 'all'])
            ->assertForbidden()->assertJsonPath('code', '2fa_fresh_required');
    }

    // ---- what a role can never carry ---------------------------------------------

    public function test_an_explicit_only_key_cannot_be_given_to_a_role_and_nothing_is_half_applied(): void
    {
        $this->login($this->manager());
        $role = $this->createRole('auditors');

        $this->putJson(self::BASE.'/roles/auditors/permissions', [
            'version' => $role['version'],
            'permissions' => [P::ACCOUNTS_VIEW, P::ACCOUNTS_EXPORT],
        ])->assertStatus(422)
            ->assertJsonPath('code', 'explicit_only_not_role_assignable')
            ->assertJsonPath('permission', P::ACCOUNTS_EXPORT);

        $this->assertSame([], app(P::class)->roleKeys('auditors'), 'the valid half was written anyway');
    }

    public function test_billing_cannot_be_given_anything_outside_its_allow_list(): void
    {
        $this->login($this->manager());
        $version = (int) PlatformRole::query()->where('key', 'billing')->value('lock_version');

        $this->putJson(self::BASE.'/roles/billing/permissions', [
            'version' => $version,
            'permissions' => [P::ACTIVATIONS_VIEW, P::ACCOUNTS_VIEW],
        ])->assertStatus(422)->assertJsonPath('code', 'billing_role_restricted');
    }

    public function test_the_scope_default_and_unknown_keys_are_not_permissions(): void
    {
        $this->login($this->manager());
        $role = $this->createRole('ops');

        $this->putJson(self::BASE.'/roles/ops/permissions', ['version' => $role['version'], 'permissions' => [P::SCOPE_DEFAULT_KEY]])
            ->assertStatus(422)->assertJsonPath('code', 'scope_is_not_a_permission');
        $this->putJson(self::BASE.'/roles/ops/permissions', ['version' => $role['version'], 'permissions' => ['platform.everything']])
            ->assertStatus(422)->assertJsonPath('code', 'unknown_permission');
    }

    public function test_a_permission_set_is_replaced_whole_and_audited_as_a_diff(): void
    {
        $this->login($this->manager());
        $role = $this->createRole('ops');

        $first = $this->putJson(self::BASE.'/roles/ops/permissions', [
            'version' => $role['version'],
            'permissions' => [P::ACCOUNTS_VIEW, P::ACCOUNTS_UPDATE],
        ])->assertOk()->json('role');
        $this->assertSame([P::ACCOUNTS_UPDATE, P::ACCOUNTS_VIEW], $first['permissions']);

        $second = $this->putJson(self::BASE.'/roles/ops/permissions', [
            'version' => $first['version'],
            'permissions' => [P::ACCOUNTS_VIEW, P::TELEGRAM_LOOKUP_USE],
        ])->assertOk()->json('role');
        $this->assertSame([P::ACCOUNTS_VIEW, P::TELEGRAM_LOOKUP_USE], $second['permissions']);

        $audit = DB::table('audit_events')->where('action', 'platform.role.permissions_changed')->orderByDesc('id')->first();
        $this->assertNotNull($audit);
        $metadata = json_decode((string) $audit->metadata, true);
        $this->assertSame([P::TELEGRAM_LOOKUP_USE], $metadata['added']);
        $this->assertSame([P::ACCOUNTS_UPDATE], $metadata['removed']);
    }

    public function test_a_stale_version_is_refused_rather_than_overwriting(): void
    {
        $this->login($this->manager());
        $role = $this->createRole('ops');

        $this->patchJson(self::BASE.'/roles/ops', ['version' => $role['version'], 'name' => 'العمليات'])->assertOk();

        // The second editor still holds the version the first one read.
        $this->putJson(self::BASE.'/roles/ops/permissions', [
            'version' => $role['version'],
            'permissions' => [P::ACCOUNTS_VIEW],
        ])->assertStatus(409)->assertJsonPath('code', 'role_version_conflict');

        $this->assertSame([], app(P::class)->roleKeys('ops'));
    }

    public function test_the_default_scope_of_an_intake_identity_role_cannot_be_widened(): void
    {
        $this->login($this->manager());
        $version = (int) PlatformRole::query()->where('key', 'sender')->value('lock_version');

        $this->patchJson(self::BASE.'/roles/sender', ['version' => $version, 'account_scope_default' => 'all'])
            ->assertStatus(422)->assertJsonPath('code', 'assignment_role_scope');
    }

    // ---- deactivation and deletion ---------------------------------------------------

    public function test_a_system_role_cannot_be_deactivated_or_deleted(): void
    {
        $this->login($this->manager());
        $version = (int) PlatformRole::query()->where('key', 'employee')->value('lock_version');

        $this->patchJson(self::BASE.'/roles/employee', ['version' => $version, 'is_active' => false])
            ->assertStatus(409)->assertJsonPath('code', 'system_role_protected');
        $this->deleteJson(self::BASE.'/roles/employee', ['version' => $version])
            ->assertStatus(409)->assertJsonPath('code', 'system_role_protected');
    }

    public function test_a_deactivated_role_keeps_its_members_but_cannot_be_newly_assigned(): void
    {
        $this->customRole('seasonal', [P::ACCOUNTS_VIEW, P::ACCOUNTS_UPDATE]);
        $member = $this->user('seasonal');
        $newcomer = $this->user(User::ROLE_EMPLOYEE);
        $this->login($this->manager());

        $this->patchJson(self::BASE.'/roles/seasonal', ['version' => 1, 'is_active' => false])
            ->assertOk()->assertJsonPath('role.is_active', false);
        $this->assertDatabaseHas('audit_events', ['action' => 'platform.role.deactivated']);

        // The existing member keeps working: deactivation never strips access.
        $this->assertTrue($this->allows($member, P::ACCOUNTS_UPDATE));

        // Nobody new can be given it.
        $this->patchJson('/api/platform/admin/users/'.$newcomer->id, ['role' => 'seasonal'])->assertStatus(422);
        $this->postJson('/api/platform/admin/users/invite', [
            'email' => 'seasonal@access.test', 'name' => 'Seasonal', 'role' => 'seasonal',
        ])->assertStatus(422);
        $this->assertSame(User::ROLE_EMPLOYEE, $newcomer->fresh()->role);

        // Re-sending the member's own, unchanged role is not an assignment.
        $this->patchJson('/api/platform/admin/users/'.$member->id, ['name' => 'اسم جديد', 'role' => 'seasonal'])->assertOk();
        $this->assertSame('اسم جديد', $member->fresh()->name);
    }

    public function test_an_active_custom_role_can_be_assigned_and_invited(): void
    {
        $this->customRole('field_team', [P::ACCOUNTS_VIEW]);
        $target = $this->user(User::ROLE_EMPLOYEE);
        $this->login($this->manager());

        $this->patchJson('/api/platform/admin/users/'.$target->id, ['role' => 'field_team'])->assertOk();
        $this->assertSame('field_team', $target->fresh()->role);
        $this->assertFalse((bool) $target->fresh()->is_admin);

        $this->postJson('/api/platform/admin/users/invite', [
            'email' => 'field@access.test', 'name' => 'Field', 'role' => 'field_team',
        ])->assertSuccessful();
        $this->assertDatabaseHas('user_invites', ['email' => 'field@access.test', 'role' => 'field_team']);
    }

    public function test_a_role_somebody_holds_cannot_be_deleted_and_an_unused_one_can(): void
    {
        $this->customRole('temp_role', [P::ACCOUNTS_VIEW]);
        $member = $this->user('temp_role');
        $this->login($this->manager());

        $this->deleteJson(self::BASE.'/roles/temp_role', ['version' => 1])
            ->assertStatus(409)
            ->assertJsonPath('code', 'role_in_use')
            ->assertJsonPath('users', 1);
        $this->assertDatabaseHas('platform_roles', ['key' => 'temp_role']);

        $member->forceFill(['role' => User::ROLE_EMPLOYEE])->save();
        $this->deleteJson(self::BASE.'/roles/temp_role', ['version' => 1])->assertOk();

        $this->assertDatabaseMissing('platform_roles', ['key' => 'temp_role']);
        $this->assertSame([], app(P::class)->roleKeys('temp_role'), 'permission rows outlived their role');
        $this->assertDatabaseHas('audit_events', ['action' => 'platform.role.deleted']);
    }

    // ---- what a custom-role member gets ------------------------------------------------

    public function test_a_custom_role_member_gets_a_permission_driven_workspace_and_no_admin_area(): void
    {
        $this->customRole('field_team', [P::ACCOUNTS_VIEW], scopeAll: true);
        $member = $this->login($this->user('field_team'));

        $workspace = $this->getJson('/api/platform/workspace')->assertOk()->json('workspace');
        $this->assertSame('staff', $workspace['key']);
        $hrefs = array_column($workspace['navigation'], 'href');
        $this->assertContains('/tools/accounts', $hrefs);
        $this->assertNotContains('/admin/users', $hrefs);

        $this->getJson('/api/platform/admin/users')->assertForbidden();
        $this->assertSame(['101', '102', '201', '202'], $this->visibleNumbers($member));
    }

    /** @return array<string,mixed> */
    private function createRole(string $key): array
    {
        return $this->postJson(self::BASE.'/roles', [
            'key' => $key,
            'name' => 'دور '.$key,
            'account_scope_default' => 'restricted',
        ])->assertCreated()->json('role');
    }
}
