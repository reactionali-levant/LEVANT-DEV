<?php

declare(strict_types=1);

namespace Tests\Feature\Platform\AccessControl;

use App\Models\User;
use App\Platform\Auth\Services\PlatformPermissionService as P;
use App\Platform\Auth\Support\PermissionCatalog;
use App\Platform\Auth\Support\PermissionDecision;

/**
 * «المستخدمون»: one person's effective permissions, and changing one of them.
 */
final class UserPermissionOverrideApiTest extends AccessControlTestCase
{
    private const BASE = '/api/platform/admin/access/users/';

    public function test_a_deny_takes_a_role_permission_away_from_one_person_and_is_audited(): void
    {
        $target = $this->user(User::ROLE_EMPLOYEE);
        $colleague = $this->user(User::ROLE_EMPLOYEE);
        $this->login($this->manager());

        $this->putJson(self::BASE.$target->id.'/permission-overrides', [
            'permission' => P::ACCOUNTS_UPDATE,
            'state' => 'deny',
        ])->assertOk()
            ->assertJsonPath('override', 'deny')
            ->assertJsonPath('allowed', false)
            ->assertJsonPath('source', PermissionDecision::SOURCE_DENIED);

        $this->assertFalse($this->allows($target, P::ACCOUNTS_UPDATE));
        $this->assertTrue($this->allows($colleague, P::ACCOUNTS_UPDATE), 'the role itself was changed');
        $this->assertDatabaseHas('audit_events', ['action' => 'platform.permission.override_changed', 'result' => 'success']);
    }

    public function test_inherit_removes_the_row_and_restores_the_role(): void
    {
        $target = $this->user(User::ROLE_EMPLOYEE);
        $this->rowOverride($target, P::ACCOUNTS_UPDATE, P::EFFECT_DENY);
        $this->login($this->manager());

        $this->putJson(self::BASE.$target->id.'/permission-overrides', [
            'permission' => P::ACCOUNTS_UPDATE,
            'state' => 'inherit',
        ])->assertOk()->assertJsonPath('allowed', true)->assertJsonPath('source', PermissionDecision::SOURCE_ROLE);

        $this->assertDatabaseMissing('platform_user_permissions', ['user_id' => $target->id]);
    }

    public function test_an_allow_adds_one_permission_for_one_person(): void
    {
        $target = $this->user(User::ROLE_EMPLOYEE);
        $this->login($this->manager());

        $this->assertFalse($this->allows($target, P::TELEGRAM_LOOKUP_AUDIT_VIEW), 'control: the role lacks it');

        $this->putJson(self::BASE.$target->id.'/permission-overrides', [
            'permission' => P::TELEGRAM_LOOKUP_AUDIT_VIEW,
            'state' => 'allow',
        ])->assertOk()->assertJsonPath('allowed', true)->assertJsonPath('source', PermissionDecision::SOURCE_ALLOWED);

        $this->assertTrue($this->allows($target, P::TELEGRAM_LOOKUP_AUDIT_VIEW));
    }

    public function test_the_refusals(): void
    {
        $manager = $this->manager();
        $target = $this->user(User::ROLE_EMPLOYEE);
        $billing = $this->user(User::ROLE_BILLING);
        $this->login($manager);

        $this->putJson(self::BASE.$manager->id.'/permission-overrides', ['permission' => P::ACCOUNTS_UPDATE, 'state' => 'deny'])
            ->assertStatus(422)->assertJsonPath('code', 'cannot_self');
        $this->putJson(self::BASE.$target->id.'/permission-overrides', ['permission' => P::ACCOUNTS_EXPORT, 'state' => 'deny'])
            ->assertStatus(422)->assertJsonPath('code', 'explicit_only_has_no_deny');
        $this->putJson(self::BASE.$billing->id.'/permission-overrides', ['permission' => P::ACCOUNTS_VIEW, 'state' => 'allow'])
            ->assertStatus(422)->assertJsonPath('code', 'billing_role_restricted');
        $this->putJson(self::BASE.$target->id.'/permission-overrides', ['permission' => P::SCOPE_DEFAULT_KEY, 'state' => 'allow'])
            ->assertStatus(422)->assertJsonPath('code', 'scope_is_not_a_permission');
        $this->putJson(self::BASE.$target->id.'/permission-overrides', ['permission' => 'made.up', 'state' => 'allow'])
            ->assertStatus(422)->assertJsonPath('code', 'unknown_permission');

        $this->assertDatabaseMissing('platform_user_permissions', ['user_id' => $target->id]);
        $this->assertDatabaseMissing('platform_user_permissions', ['user_id' => $billing->id]);
    }

    public function test_an_explicit_only_key_is_granted_by_name_through_the_same_endpoint(): void
    {
        $target = $this->user(User::ROLE_EMPLOYEE);
        $this->login($this->manager());

        $this->putJson(self::BASE.$target->id.'/permission-overrides', ['permission' => P::ACCOUNTS_EXPORT, 'state' => 'allow'])
            ->assertOk()->assertJsonPath('source', PermissionDecision::SOURCE_NAMED_GRANT);

        $this->assertTrue($this->allows($target, P::ACCOUNTS_EXPORT));
    }

    public function test_an_administrator_without_the_named_key_cannot_change_anybody(): void
    {
        $target = $this->user(User::ROLE_EMPLOYEE);
        $this->login($this->user(User::ROLE_ADMIN));

        $this->putJson(self::BASE.$target->id.'/permission-overrides', ['permission' => P::ACCOUNTS_UPDATE, 'state' => 'deny'])
            ->assertForbidden();
        $this->assertTrue($this->allows($target, P::ACCOUNTS_UPDATE));
        $this->assertDatabaseHas('audit_events', ['action' => 'platform.permission.override_denied', 'result' => 'denied']);
    }

    public function test_the_effective_view_lists_every_catalog_key_with_its_source(): void
    {
        $target = $this->user(User::ROLE_EMPLOYEE);
        $this->rowOverride($target, P::ACCOUNTS_UPDATE, P::EFFECT_DENY);
        $this->rowOverride($target, P::TELEGRAM_LOOKUP_AUDIT_VIEW, P::EFFECT_ALLOW);
        $this->login($this->manager());

        $body = $this->getJson(self::BASE.$target->id)->assertOk()->json();

        $this->assertTrue($body['can_manage_permissions']);
        $byKey = array_column($body['permissions'], null, 'key');
        $this->assertSame(array_keys(PermissionCatalog::ENTRIES), array_keys($byKey));
        $this->assertSame(['allowed' => false, 'source' => 'denied', 'override' => 'deny', 'role_grants' => true],
            array_intersect_key($byKey[P::ACCOUNTS_UPDATE], array_flip(['allowed', 'source', 'override', 'role_grants'])));
        $this->assertSame('allowed', $byKey[P::TELEGRAM_LOOKUP_AUDIT_VIEW]['source']);
        $this->assertSame('role', $byKey[P::ACCOUNTS_VIEW]['source']);
        $this->assertSame('named_only', $byKey[P::ACCOUNTS_EXPORT]['source']);
        $this->assertArrayNotHasKey(P::SCOPE_DEFAULT_KEY, $byKey, 'the scope default is not shown as a permission');
    }
}
