<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\StarlinkIntake\Models\IntakeGroup;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Auth\Services\TwoFactorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Separate capabilities over one Classification record.
 *
 * Consolidating two pages into one must not consolidate the permissions behind
 * them. Four distinct responsibilities now act on the same record, and each has
 * to stand alone:
 *
 *   hierarchy administration     create entities and places under it
 *   intake administration        its Telegram group, senders, supervisors, operators
 *   access administration        who may see its accounts
 *   reading                      see the structure, change nothing
 *
 * Every case asserts the capability flags the server computes AND the endpoint
 * behaviour, because a button hidden by a flag while the endpoint still accepts
 * the request is not a permission — it is a decoration.
 */
final class ClassificationPermissionMatrixTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = '/api/accounts/master-data/admin/classifications';

    /**
     * The permissions in this test that no role can confer.
     *
     * Mirrors PlatformPermissionService::EXPLICIT_ONLY for the keys used here —
     * a private const there, and duplicating only what this test grants keeps
     * the failure obvious if the tier of one of them ever changes.
     */
    private const EXPLICIT_ONLY_IN_TEST = [
        PlatformPermissionService::MASTER_DATA_CLASSIFICATIONS_MANAGE,
        PlatformPermissionService::ACCOUNTS_SCOPE_GRANTS_MANAGE,
    ];

    public function test_an_intake_administrator_configures_routing_but_not_access(): void
    {
        $this->loginWith(User::ROLE_EMPLOYEE, [PlatformPermissionService::MASTER_DATA_CLASSIFICATIONS_MANAGE]);
        $classification = Classification::create(['name' => 'شركة الشام']);
        $group = $this->group();

        $detail = $this->getJson(self::ADMIN."/{$classification->id}")->assertOk();
        $detail->assertJsonPath('capabilities.can_manage_group', true);
        $detail->assertJsonPath('capabilities.can_manage_supervisors', true);
        // Holding intake administration must not confer scope-grant administration.
        $detail->assertJsonPath('capabilities.can_manage_user_grants', false);

        $this->postJson(self::ADMIN."/{$classification->id}/intake-group", ['intake_group_id' => $group->id])
            ->assertOk();
        $this->postJson(self::ADMIN."/{$classification->id}/users", ['user_id' => User::factory()->create()->id])
            ->assertStatus(403);
    }

    public function test_a_hierarchy_manager_builds_the_structure_but_cannot_touch_telegram_routing(): void
    {
        $this->loginWith(User::ROLE_EMPLOYEE, [
            PlatformPermissionService::MASTER_DATA_ENTITIES_MANAGE,
            PlatformPermissionService::MASTER_DATA_PLACES_MANAGE,
        ]);
        $classification = Classification::create(['name' => 'شركة الشام']);
        $group = $this->group();

        $detail = $this->getJson(self::ADMIN."/{$classification->id}")->assertOk();
        $detail->assertJsonPath('capabilities.can_create_entity', true);
        $detail->assertJsonPath('capabilities.can_manage_group', false);
        $detail->assertJsonPath('capabilities.can_manage_supervisors', false);
        // And the routing configuration itself is withheld, not merely unbuttoned.
        $detail->assertJsonPath('intake', null);

        $this->postJson('/api/accounts/master-data/admin/entities', [
            'name' => 'المدير محمد', 'classification_id' => $classification->id,
        ])->assertCreated();

        $this->postJson(self::ADMIN."/{$classification->id}/intake-group", ['intake_group_id' => $group->id])
            ->assertStatus(403);
        $this->assertNull($classification->fresh()->intake_group_id);
    }

    public function test_an_access_administrator_grants_scope_but_cannot_configure_routing(): void
    {
        $this->loginWith(User::ROLE_EMPLOYEE, [PlatformPermissionService::ACCOUNTS_SCOPE_GRANTS_MANAGE]);
        $classification = Classification::create(['name' => 'شركة الشام']);
        $subject = User::factory()->create();

        $detail = $this->getJson(self::ADMIN."/{$classification->id}")->assertOk();
        $detail->assertJsonPath('capabilities.can_manage_user_grants', true);
        $detail->assertJsonPath('capabilities.can_manage_operators', false);

        $this->postJson(self::ADMIN."/{$classification->id}/users", ['user_id' => $subject->id])->assertOk();
        $this->postJson(self::ADMIN."/{$classification->id}/operators", ['operator_id' => 1])->assertStatus(403);
    }

    public function test_billing_cannot_read_the_structure_at_all(): void
    {
        // This used to assert that Billing *reads* the classification and
        // simply cannot change it. That was the defect: Billing held
        // starlink-accounts.view, which is what every hierarchy endpoint gates
        // on, so a requests-only role could enumerate the whole structure.
        // Billing is now refused the record entirely, and the refusal must not
        // name it.
        $this->loginWith(User::ROLE_BILLING, []);
        $classification = Classification::create(['name' => 'شركة الشام']);
        $group = $this->group();

        $detail = $this->getJson(self::ADMIN."/{$classification->id}")->assertStatus(403);
        $detail->assertJsonPath('code', 'forbidden');
        $this->assertNull($detail->json('record'));
        $this->assertNull($detail->json('capabilities'));
        $this->assertStringNotContainsString('شركة الشام', (string) $detail->getContent());

        $this->postJson(self::ADMIN."/{$classification->id}/intake-group", ['intake_group_id' => $group->id])->assertStatus(403);
        $this->postJson(self::ADMIN."/{$classification->id}/supervisors", ['user_id' => 1])->assertStatus(403);
        $this->postJson(self::ADMIN."/{$classification->id}/operators", ['operator_id' => 1])->assertStatus(403);
        $this->postJson('/api/accounts/master-data/admin/entities', [
            'name' => 'جهة', 'classification_id' => $classification->id,
        ])->assertStatus(403);

        $this->assertNull($classification->fresh()->intake_group_id);
    }

    public function test_a_read_only_employee_still_reads_the_structure_and_changes_nothing(): void
    {
        // The "reads but cannot write" case the Billing test used to cover.
        // An employee holds starlink-accounts.view and neither management
        // permission, so the page loads with every control off and both
        // permission-filtered sections withheld.
        $this->loginWith(User::ROLE_EMPLOYEE, []);
        $classification = Classification::create(['name' => 'شركة الشام']);
        $group = $this->group();

        $detail = $this->getJson(self::ADMIN."/{$classification->id}")->assertOk();
        foreach ([
            'can_create_entity', 'can_update_classification', 'can_deactivate_classification',
            'can_manage_user_grants', 'can_manage_group', 'can_manage_senders',
            'can_manage_supervisors', 'can_manage_operators',
        ] as $capability) {
            $detail->assertJsonPath("capabilities.{$capability}", false);
        }
        // Withheld, not empty — the shape is identical either way, so the two
        // flags are what a client reads to tell them apart.
        $detail->assertJsonPath('intake', null);
        $detail->assertJsonPath('intake_withheld', true);
        $detail->assertJsonPath('users', ['direct' => [], 'inherited' => []]);
        $detail->assertJsonPath('users_withheld', true);

        $this->postJson(self::ADMIN."/{$classification->id}/intake-group", ['intake_group_id' => $group->id])->assertStatus(403);
        $this->postJson(self::ADMIN."/{$classification->id}/supervisors", ['user_id' => 1])->assertStatus(403);
        $this->postJson('/api/accounts/master-data/admin/entities', [
            'name' => 'جهة', 'classification_id' => $classification->id,
        ])->assertStatus(403);

        $this->assertNull($classification->fresh()->intake_group_id);
    }

    public function test_an_admin_holding_every_grant_can_do_all_of_it(): void
    {
        $this->loginWith(User::ROLE_ADMIN, [
            PlatformPermissionService::MASTER_DATA_CLASSIFICATIONS_MANAGE,
            PlatformPermissionService::ACCOUNTS_SCOPE_GRANTS_MANAGE,
        ]);
        $classification = Classification::create(['name' => 'شركة الشام']);
        $group = $this->group();

        $detail = $this->getJson(self::ADMIN."/{$classification->id}")->assertOk();
        foreach ([
            'can_manage_group', 'can_manage_senders', 'can_manage_supervisors',
            'can_manage_operators', 'can_manage_user_grants', 'can_create_entity',
        ] as $capability) {
            $detail->assertJsonPath("capabilities.{$capability}", true);
        }

        $this->postJson(self::ADMIN."/{$classification->id}/intake-group", ['intake_group_id' => $group->id])->assertOk();
        $supervisor = User::factory()->create(['telegram_chat_id' => '700200', 'role' => User::ROLE_CLASSIFICATION_SUPERVISOR]);
        $this->postJson(self::ADMIN."/{$classification->id}/supervisors", ['user_id' => $supervisor->id])->assertOk();
        $this->postJson(self::ADMIN."/{$classification->id}/users", ['user_id' => User::factory()->create()->id])->assertOk();
    }

    // ---- helpers -----------------------------------------------------------

    private function group(): IntakeGroup
    {
        return IntakeGroup::create([
            'name' => 'مجموعة', 'telegram_chat_id' => '-1001', 'is_active' => true,
        ]);
    }

    /**
     * Signs in with a given set of permissions.
     *
     * The platform has two tiers and they are granted in different places: a
     * role-grantable permission lives in platform_role_permissions keyed on the
     * role, while an EXPLICIT_ONLY permission is a per-user grant. Granting an
     * explicit-only permission at role level (or the reverse) has no effect at
     * all, so the helper routes each one correctly rather than writing both.
     *
     * @param  list<string>  $permissions
     */
    private function loginWith(string $role, array $permissions): User
    {
        $user = User::factory()->create([
            'role' => $role,
            'is_admin' => $role === User::ROLE_ADMIN,
            'password' => 'CorrectHorse99',
        ]);

        foreach ($permissions as $permission) {
            $permissionId = DB::table('platform_permissions')->where('key', $permission)->value('id');
            $this->assertNotNull($permissionId, "permission not seeded: {$permission}");

            if (in_array($permission, self::EXPLICIT_ONLY_IN_TEST, true)) {
                DB::table('platform_user_permissions')->insert([
                    'user_id' => $user->id, 'permission_id' => $permissionId,
                    'granted_by_user_id' => $user->id, 'granted_at' => now(),
                    'created_at' => now(), 'updated_at' => now(),
                ]);

                continue;
            }

            DB::table('platform_role_permissions')->insertOrIgnore([
                'role' => $role, 'permission_id' => $permissionId,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $service = app(TwoFactorService::class);
        $payload = $service->beginSetup($user);
        $service->confirmSetup($user, $this->totpCodeFor($payload['secret']));

        $user = $user->fresh();
        $this->actingAs($user);
        $this->withSession(['2fa_verified_at' => time()]);
        $this->withHeaders(['Referer' => 'http://localhost/']);

        return $user;
    }

    private function totpCodeFor(string $secret): string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $b32 = strtoupper((string) preg_replace('/[^A-Z2-7]/i', '', $secret));
        $out = '';
        $buf = 0;
        $bits = 0;
        for ($i = 0, $n = strlen($b32); $i < $n; $i++) {
            $buf = ($buf << 5) | strpos($alphabet, $b32[$i]);
            $bits += 5;
            if ($bits >= 8) {
                $bits -= 8;
                $out .= chr(($buf >> $bits) & 0xFF);
            }
        }
        $h = hash_hmac('sha1', pack('N*', 0).pack('N*', (int) floor(time() / 30)), $out, true);
        $o = ord($h[strlen($h) - 1]) & 0x0F;
        $v = ((ord($h[$o]) & 0x7F) << 24) | ((ord($h[$o + 1]) & 0xFF) << 16)
            | ((ord($h[$o + 2]) & 0xFF) << 8) | (ord($h[$o + 3]) & 0xFF);

        return str_pad((string) ($v % 1000000), 6, '0', STR_PAD_LEFT);
    }
}
