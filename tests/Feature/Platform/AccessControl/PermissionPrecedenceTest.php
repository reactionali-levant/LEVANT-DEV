<?php

declare(strict_types=1);

namespace Tests\Feature\Platform\AccessControl;

use App\Models\User;
use App\Platform\Auth\Services\PlatformPermissionService as P;
use App\Platform\Auth\Support\PermissionCatalog;
use App\Platform\Auth\Support\PermissionDecision;
use Illuminate\Support\Facades\DB;

/**
 * The precedence `PlatformPermissionService::decide()` implements, rung by rung.
 *
 *   disabled > unknown > billing allow-list > EXPLICIT_ONLY (named allow only)
 *   > scope default (role only) > named deny > named allow > role > no
 *
 * Every rung is asserted with a control beside it: a deny that "works" on a
 * key the role never granted proves nothing, so each refusal is paired with
 * the same person holding the permission a moment earlier.
 */
final class PermissionPrecedenceTest extends AccessControlTestCase
{
    /**
     * The first rung — listed above and, until now, asserted nowhere. Removing
     * it failed no test in the suite, because every surface also refuses a
     * disabled person on its own (the session gate, the token gate, each bot's
     * identity check). Those are separate guards; this is the one the service
     * layer answers with, so it is asserted here, against all three ways to
     * hold a key: the role, a named allow, and a named grant of an
     * EXPLICIT_ONLY key.
     */
    public function test_a_disabled_person_holds_nothing_whatever_their_role_or_named_grants(): void
    {
        $admin = $this->user(User::ROLE_ADMIN);
        $this->rowOverride($admin, P::TELEGRAM_LOOKUP_AUDIT_VIEW, P::EFFECT_ALLOW);
        $this->grantNamed($admin, P::ACCOUNTS_EXPORT);
        $keys = [P::ACCOUNTS_UPDATE, P::TELEGRAM_LOOKUP_AUDIT_VIEW, P::ACCOUNTS_EXPORT];
        foreach ($keys as $key) {
            $this->assertTrue($this->allows($admin, $key), "control: {$key} is held while enabled");
        }

        $admin->forceFill(['disabled_at' => now()])->save();

        foreach ($keys as $key) {
            $this->assertFalse($this->allows($admin->fresh(), $key), $key);
            $this->assertSame(PermissionDecision::SOURCE_DISABLED, app(P::class)->explain($admin->fresh(), $key)->source, $key);
        }
    }

    public function test_a_role_grant_is_held_and_says_so(): void
    {
        $employee = $this->user(User::ROLE_EMPLOYEE);

        $decision = app(P::class)->explain($employee, P::ACCOUNTS_UPDATE);

        $this->assertTrue($decision->allowed);
        $this->assertSame(PermissionDecision::SOURCE_ROLE, $decision->source);
    }

    public function test_an_explicit_deny_beats_the_role(): void
    {
        $employee = $this->user(User::ROLE_EMPLOYEE);
        $this->assertTrue($this->allows($employee, P::ACCOUNTS_UPDATE), 'control: the role grants it');

        $this->rowOverride($employee, P::ACCOUNTS_UPDATE, P::EFFECT_DENY);

        $this->assertFalse($this->allows($employee, P::ACCOUNTS_UPDATE));
        $this->assertSame(PermissionDecision::SOURCE_DENIED, app(P::class)->explain($employee->fresh(), P::ACCOUNTS_UPDATE)->source);
    }

    public function test_an_explicit_deny_beats_an_explicit_allow_because_there_is_only_one_row(): void
    {
        // One row per person and key: switching allow to deny replaces it, so
        // the two can never coexist and "deny beats allow" is structural.
        $employee = $this->user(User::ROLE_EMPLOYEE);
        // A role-grantable key the employee role does not carry, so the allow
        // is the only thing that can have granted it.
        $this->rowOverride($employee, P::TELEGRAM_LOOKUP_AUDIT_VIEW, P::EFFECT_ALLOW);
        $this->assertTrue($this->allows($employee, P::TELEGRAM_LOOKUP_AUDIT_VIEW));

        $this->rowOverride($employee, P::TELEGRAM_LOOKUP_AUDIT_VIEW, P::EFFECT_DENY);

        $this->assertFalse($this->allows($employee, P::TELEGRAM_LOOKUP_AUDIT_VIEW));
        $this->assertSame(1, DB::table('platform_user_permissions')->where('user_id', $employee->id)->count());
    }

    public function test_an_explicit_allow_adds_what_the_role_lacks(): void
    {
        $finance = $this->user(User::ROLE_FINANCE);
        $this->assertFalse($this->allows($finance, P::ACCOUNTS_VIEW), 'control: finance has no account view');

        $this->rowOverride($finance, P::ACCOUNTS_VIEW, P::EFFECT_ALLOW);

        $this->assertTrue($this->allows($finance, P::ACCOUNTS_VIEW));
        $this->assertSame(PermissionDecision::SOURCE_ALLOWED, app(P::class)->explain($finance->fresh(), P::ACCOUNTS_VIEW)->source);
    }

    public function test_inherit_restores_the_role_answer(): void
    {
        $employee = $this->user(User::ROLE_EMPLOYEE);
        $this->rowOverride($employee, P::ACCOUNTS_UPDATE, P::EFFECT_DENY);
        $this->assertFalse($this->allows($employee, P::ACCOUNTS_UPDATE));

        DB::table('platform_user_permissions')->where('user_id', $employee->id)->delete();

        $this->assertTrue($this->allows($employee, P::ACCOUNTS_UPDATE));
    }

    public function test_an_explicit_only_key_is_never_conferred_by_a_role_row(): void
    {
        // The row is inserted by hand, the way a careless seed or a direct SQL
        // fix would. EXPLICIT_ONLY means the role table is not consulted.
        $admin = $this->user(User::ROLE_ADMIN);
        DB::table('platform_role_permissions')->insert([
            'role' => User::ROLE_ADMIN,
            'permission_id' => DB::table('platform_permissions')->where('key', P::ACCOUNTS_EXPORT)->value('id'),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assertFalse($this->allows($admin, P::ACCOUNTS_EXPORT));
        $this->assertSame(PermissionDecision::SOURCE_NAMED_ONLY, app(P::class)->explain($admin->fresh(), P::ACCOUNTS_EXPORT)->source);

        // Control: the named path is the one that works.
        $this->grantNamed($admin, P::ACCOUNTS_EXPORT);
        $this->assertTrue($this->allows($admin, P::ACCOUNTS_EXPORT));
    }

    public function test_a_deny_row_is_never_read_as_a_named_grant(): void
    {
        // The escalation this whole column could introduce: a reader that asks
        // "is there a row" instead of "is there an ALLOW row".
        $admin = $this->user(User::ROLE_ADMIN);
        $this->rowOverride($admin, P::PERMISSIONS_MANAGE, P::EFFECT_DENY);

        $this->assertFalse(app(P::class)->hasExplicitPermission($admin->fresh(), P::PERMISSIONS_MANAGE));
        $this->assertFalse($this->allows($admin, P::PERMISSIONS_MANAGE));
    }

    public function test_billing_cannot_be_widened_by_a_named_allow(): void
    {
        $billing = $this->user(User::ROLE_BILLING);
        $this->rowOverride($billing, P::ACCOUNTS_VIEW, P::EFFECT_ALLOW);

        $this->assertFalse($this->allows($billing, P::ACCOUNTS_VIEW));
        $this->assertSame(PermissionDecision::SOURCE_BILLING_RESTRICTED, app(P::class)->explain($billing->fresh(), P::ACCOUNTS_VIEW)->source);
        // Control: a key on the allow-list still resolves normally.
        $this->assertTrue($this->allows($billing, P::ACTIVATIONS_PROCESS));
    }

    public function test_a_disabled_person_holds_nothing(): void
    {
        $admin = $this->user(User::ROLE_ADMIN);
        $this->assertTrue($this->allows($admin, P::ACCOUNTS_VIEW));

        $admin->forceFill(['disabled_at' => now()])->save();

        $this->assertFalse($this->allows($admin, P::ACCOUNTS_VIEW));
    }

    public function test_an_unknown_key_is_held_by_nobody(): void
    {
        $admin = $this->user(User::ROLE_ADMIN);
        $this->rowOverride($admin, 'made.up.key', P::EFFECT_ALLOW);

        $this->assertFalse($this->allows($admin, 'made.up.key'));
    }

    public function test_the_scope_default_key_ignores_a_person_row(): void
    {
        // A person's scope is `users.account_scope_mode`; a row on this key is
        // not how anybody is widened or narrowed.
        $finance = $this->user(User::ROLE_FINANCE);
        $this->rowOverride($finance, P::SCOPE_DEFAULT_KEY, P::EFFECT_ALLOW);

        $this->assertFalse($this->allows($finance, P::SCOPE_DEFAULT_KEY));
    }

    public function test_a_role_change_recalculates_and_a_deny_follows_the_person(): void
    {
        $this->customRole('field_team', [P::ACCOUNTS_VIEW, P::ACCOUNTS_UPDATE]);
        $this->customRole('read_only', [P::ACCOUNTS_VIEW]);
        $person = $this->user('field_team');
        $this->assertTrue($this->allows($person, P::ACCOUNTS_UPDATE));

        $person->forceFill(['role' => 'read_only'])->save();
        $this->assertFalse($this->allows($person, P::ACCOUNTS_UPDATE), 'the new role does not grant it');

        // A deny written against this person stays with this person.
        $this->rowOverride($person, P::ACCOUNTS_VIEW, P::EFFECT_DENY);
        $person->forceFill(['role' => 'field_team'])->save();
        $this->assertFalse($this->allows($person, P::ACCOUNTS_VIEW));
        $this->assertTrue($this->allows($person, P::ACCOUNTS_UPDATE));
    }

    public function test_the_page_view_and_the_evaluator_never_disagree(): void
    {
        // explainAll() feeds the access page; allows() feeds every route. They
        // share decide(), and this proves it for every catalog key on a spread
        // of people rather than trusting the refactor.
        $this->customRole('mixed', [P::ACCOUNTS_VIEW, P::ACCOUNTS_UPDATE, P::SENDERS_MANAGE]);
        $people = [
            $this->user(User::ROLE_ADMIN),
            $this->user(User::ROLE_EMPLOYEE),
            $this->user(User::ROLE_BILLING),
            $this->user(User::ROLE_FINANCE),
            $this->user('mixed'),
        ];
        $this->rowOverride($people[1], P::ACCOUNTS_UPDATE, P::EFFECT_DENY);
        $this->rowOverride($people[4], P::TELEGRAM_LOOKUP_AUDIT_VIEW, P::EFFECT_ALLOW);
        $this->grantNamed($people[0], P::ACCOUNTS_EXPORT);

        foreach ($people as $person) {
            $person = $person->fresh();
            $all = app(P::class)->explainAll($person);
            foreach (app(P::class)->knownKeys() as $key) {
                $this->assertSame(
                    app(P::class)->allows($person, $key),
                    $all[$key]->allowed,
                    "{$person->role} / {$key}: the page and the evaluator disagree",
                );
            }
        }
    }

    public function test_the_catalog_labels_every_key_exactly_once(): void
    {
        // An unlabelled permission is one an administrator grants blind.
        $expected = array_values(array_diff(app(P::class)->knownKeys(), [P::SCOPE_DEFAULT_KEY]));
        $labelled = array_keys(PermissionCatalog::ENTRIES);
        sort($expected);
        sort($labelled);

        $this->assertSame($expected, $labelled);
        foreach (PermissionCatalog::ENTRIES as $key => [$group]) {
            $this->assertArrayHasKey($group, PermissionCatalog::GROUPS, "{$key} names an unknown group");
        }
    }

    public function test_the_legacy_grant_turns_a_deny_into_a_grant_and_the_legacy_revoke_leaves_a_deny_alone(): void
    {
        $manager = $this->manager();
        $target = $this->user(User::ROLE_EMPLOYEE);
        $service = app(P::class);

        $this->rowOverride($target, P::PROVIDER_BILLING_VIEW, P::EFFECT_DENY);
        $service->revokeExplicitPermission($manager, $target, P::PROVIDER_BILLING_VIEW);
        $this->assertSame('deny', DB::table('platform_user_permissions')->where('user_id', $target->id)->value('effect'),
            'a revoke of a GRANT removed a deny');

        $service->grantExplicitPermission($manager, $target, P::PROVIDER_BILLING_VIEW);
        $this->assertTrue($this->allows($target, P::PROVIDER_BILLING_VIEW));
        $this->assertSame(1, DB::table('platform_user_permissions')->where('user_id', $target->id)->count());
    }

    public function test_an_existing_grant_row_without_an_effect_value_is_a_grant(): void
    {
        // Every row written before the column existed. The default carries them.
        $admin = $this->user(User::ROLE_ADMIN);
        DB::table('platform_user_permissions')->insert([
            'user_id' => $admin->id,
            'permission_id' => DB::table('platform_permissions')->where('key', P::ACCOUNTS_IMPORT)->value('id'),
            'granted_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assertTrue($this->allows($admin, P::ACCOUNTS_IMPORT));
    }
}
