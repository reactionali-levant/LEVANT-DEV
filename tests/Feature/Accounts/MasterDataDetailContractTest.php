<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\StarlinkIntake\Models\IntakeGroup;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Auth\Services\TwoFactorService;
use App\Platform\Console\GrantExplicitPermissionCommand;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The shape of GET /api/accounts/master-data/admin/{level}/{id}.
 *
 * These assertions are about the JSON contract, not about who may see what —
 * the permission rules are covered by MasterDataAdminTest and are deliberately
 * unchanged here. What is pinned is that permission filtering changes the
 * *contents* of a section and never its *type*.
 *
 * The defect this file exists for: `show()` answered `'users' => []` for a
 * caller who could not administer scope grants. PHP serialises an empty list as
 * a JSON array, so the client's `users.direct` was `undefined` and
 * `users.direct.length` threw on all three detail pages. Every successful
 * response below is checked for that exact regression.
 */
final class MasterDataDetailContractTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Keys every successful detail response carries, whatever the level or
     * caller.
     *
     * `shareable_places` joined the set with entity-to-place sharing. It is
     * present at all three levels and for every caller — empty for a
     * classification or a place, which have no such relationship, and empty for
     * somebody who may not administer one. An absent key would make "not
     * applicable" and "not allowed" indistinguishable from a client bug, which
     * is the same failure the `users` map above exists to prevent.
     *
     * `linkable_entities` joined it on 2026-09-29 under the same rule: the
     * Place page's picker, the same relationship from the other end — present
     * everywhere, empty unless this is a Place the caller may link.
     */
    private const REQUIRED_KEYS = [
        'record', 'children', 'users', 'users_withheld', 'intake', 'intake_withheld',
        'shareable_places', 'linkable_entities', 'capabilities',
    ];

    private Classification $shams;

    private Entity $entity;

    private DistributionPlace $place;

    protected function setUp(): void
    {
        parent::setUp();

        $this->shams = Classification::create(['name' => 'شركة الشام']);
        $this->entity = new Entity;
        $this->entity->forceFill(['classification_id' => $this->shams->id, 'name' => 'المدير محمد'])->save();
        $this->place = new DistributionPlace;
        $this->place->forceFill(['entity_id' => $this->entity->id, 'name' => 'مدرسة الزهور'])->save();
    }

    /** @return list<array{string}> */
    public static function levels(): array
    {
        return [['classifications'], ['entities'], ['distribution-places']];
    }

    // ---- Actor A: admin WITHOUT the explicit scope-grant permission ---------
    //
    // ACCOUNTS_SCOPE_GRANTS_MANAGE is EXPLICIT_ONLY, so no role grants it and a
    // normal admin does not hold it. This is the population the crash hit.

    #[DataProvider('levels')]
    public function test_an_admin_without_scope_grant_management_gets_a_withheld_users_map(string $level): void
    {
        $this->loginAs(User::ROLE_ADMIN);

        $response = $this->getDetail($level);
        $response->assertOk();

        $this->assertContractShape($response->json(), $level);
        $this->assertTrue($response->json('users_withheld'));
        $this->assertSame([], $response->json('users.direct'));
        $this->assertSame([], $response->json('users.inherited'));
    }

    #[DataProvider('levels')]
    public function test_the_users_key_is_never_a_json_array(string $level): void
    {
        // The regression pin. Asserted on the raw body, because json() would
        // decode both [] and {} into the same empty PHP array and hide it.
        $this->loginAs(User::ROLE_ADMIN);

        $body = $this->getDetail($level)->assertOk()->getContent();

        $this->assertStringNotContainsString('"users":[]', (string) $body);
        $this->assertStringContainsString('"users":{"direct":[],"inherited":[]}', (string) $body);
    }

    public function test_a_withheld_users_map_leaks_no_assignment_data(): void
    {
        $holder = User::factory()->create(['name' => 'حامل المنحة', 'email' => 'holder@example.test']);
        $this->grantScope($holder, ['classification_id' => $this->shams->id]);
        $this->loginAs(User::ROLE_ADMIN);

        $body = (string) $this->getDetail('classifications')->assertOk()->getContent();

        $this->assertStringNotContainsString('holder@example.test', $body);
        $this->assertStringNotContainsString('حامل المنحة', $body);
    }

    // ---- Actor B: admin WITH the explicit scope-grant permission ------------

    #[DataProvider('levels')]
    public function test_an_admin_with_scope_grant_management_sees_the_section(string $level): void
    {
        $admin = $this->loginAs(User::ROLE_ADMIN);
        $this->grantExplicit($admin, PlatformPermissionService::ACCOUNTS_SCOPE_GRANTS_MANAGE);

        $response = $this->getDetail($level);
        $response->assertOk();

        $this->assertContractShape($response->json(), $level);
        $this->assertFalse($response->json('users_withheld'));
        $this->assertTrue($response->json('capabilities.can_manage_user_grants'));
    }

    public function test_direct_and_inherited_grants_are_reported_on_the_right_levels(): void
    {
        $admin = $this->loginAs(User::ROLE_ADMIN);
        $this->grantExplicit($admin, PlatformPermissionService::ACCOUNTS_SCOPE_GRANTS_MANAGE);

        $direct = User::factory()->create(['email' => 'direct@example.test']);
        $this->grantScope($direct, ['entity_id' => $this->entity->id]);
        $ancestor = User::factory()->create(['email' => 'ancestor@example.test']);
        $this->grantScope($ancestor, ['classification_id' => $this->shams->id]);

        $entityDetail = $this->getDetail('entities')->assertOk();
        $this->assertFalse($entityDetail->json('users_withheld'));
        $this->assertSame(['direct@example.test'], array_column($entityDetail->json('users.direct'), 'email'));
        $this->assertSame(['ancestor@example.test'], array_column($entityDetail->json('users.inherited'), 'email'));

        // A classification has no ancestor, so its inherited list is genuinely
        // empty — and says so with users_withheld false.
        $classificationDetail = $this->getDetail('classifications')->assertOk();
        $this->assertFalse($classificationDetail->json('users_withheld'));
        $this->assertSame(['ancestor@example.test'], array_column($classificationDetail->json('users.direct'), 'email'));
        $this->assertSame([], $classificationDetail->json('users.inherited'));
    }

    public function test_a_genuinely_empty_section_is_distinguishable_from_a_withheld_one(): void
    {
        $admin = $this->loginAs(User::ROLE_ADMIN);
        $this->grantExplicit($admin, PlatformPermissionService::ACCOUNTS_SCOPE_GRANTS_MANAGE);

        $response = $this->getDetail('distribution-places')->assertOk();

        // Same empty arrays as a withheld response; only the flag separates them.
        $this->assertSame([], $response->json('users.direct'));
        $this->assertSame([], $response->json('users.inherited'));
        $this->assertFalse($response->json('users_withheld'));
    }

    // ---- Actor C: a view-only caller ---------------------------------------
    //
    // `employee` is the least-privileged role that currently holds
    // starlink-accounts.view. No future role is invented here.

    #[DataProvider('levels')]
    public function test_a_view_only_employee_gets_the_full_shape_with_both_sections_withheld(string $level): void
    {
        $this->loginAs(User::ROLE_EMPLOYEE);

        $response = $this->getDetail($level);
        $response->assertOk();

        $this->assertContractShape($response->json(), $level);
        $this->assertTrue($response->json('users_withheld'));
        $this->assertNull($response->json('intake'));
        $this->assertFalse($response->json('capabilities.can_manage_user_grants'));
        $this->assertFalse($response->json('capabilities.can_manage_group'));
    }

    public function test_a_view_only_employee_sees_no_telegram_configuration(): void
    {
        $group = IntakeGroup::create(['name' => 'مجموعة الشمال', 'telegram_chat_id' => '-1009999']);
        $this->shams->forceFill(['intake_group_id' => $group->id])->save();
        IntakeSender::create([
            'telegram_id' => '778899', 'label' => 'مرسل', 'is_active' => true,
            'classification_id' => $this->shams->id,
        ]);
        $this->loginAs(User::ROLE_EMPLOYEE);

        $body = (string) $this->getDetail('classifications')->assertOk()->getContent();

        $this->assertTrue(json_decode($body, true)['intake_withheld']);
        foreach (['-1009999', '778899', 'مجموعة الشمال'] as $secret) {
            $this->assertStringNotContainsString($secret, $body);
        }
    }

    public function test_intake_is_withheld_only_for_a_classification(): void
    {
        // A classification the caller may not administer: withheld.
        $this->loginAs(User::ROLE_EMPLOYEE);
        $this->assertTrue($this->getDetail('classifications')->assertOk()->json('intake_withheld'));

        // An entity and a place have no intake configuration at all, so their
        // null is "not applicable" and must not be reported as a refusal.
        foreach (['entities', 'distribution-places'] as $level) {
            $response = $this->getDetail($level)->assertOk();
            $this->assertNull($response->json('intake'));
            $this->assertFalse($response->json('intake_withheld'), "{$level} has no intake section to withhold.");
        }
    }

    public function test_an_intake_administrator_receives_the_configuration_and_no_withheld_flag(): void
    {
        $admin = $this->loginAs(User::ROLE_ADMIN);
        $this->grantExplicit($admin, PlatformPermissionService::MASTER_DATA_CLASSIFICATIONS_MANAGE);

        $response = $this->getDetail('classifications')->assertOk();

        $this->assertFalse($response->json('intake_withheld'));
        $this->assertIsArray($response->json('intake'));
        foreach (['senders', 'supervisors', 'operators'] as $key) {
            $this->assertIsArray($response->json("intake.{$key}"), "intake.{$key} must be a JSON array.");
        }
        $this->assertIsBool($response->json('intake.routing_ready'));
    }

    // ---- Actor D: unauthorized ---------------------------------------------

    public function test_an_unauthenticated_caller_is_refused_without_a_payload(): void
    {
        $response = $this->getJson("/api/accounts/master-data/admin/classifications/{$this->shams->id}");

        $response->assertStatus(401);
        $this->assertNull($response->json('record'));
        $this->assertNull($response->json('users'));
    }

    public function test_a_disabled_user_is_refused_and_learns_nothing_about_the_record(): void
    {
        $user = $this->loginAs(User::ROLE_ADMIN);
        $user->forceFill(['disabled_at' => now()])->save();

        $response = $this->getDetail('classifications');

        // EnsureTwoFactorVerified kills the session and answers 401 before the
        // controller runs, so a mid-session disable drops straight to login.
        $response->assertStatus(401)->assertJsonPath('code', 'account_disabled');
        $this->assertNull($response->json('record'));
        $this->assertStringNotContainsString('شركة الشام', (string) $response->getContent());
    }

    public function test_a_caller_without_the_account_view_permission_gets_a_bare_403(): void
    {
        // The controller's own gate, reached by an authenticated and verified
        // caller whose deployment does not grant their role starlink-accounts.view.
        $this->loginAs(User::ROLE_EMPLOYEE);
        DB::table('platform_role_permissions')
            ->where('role', User::ROLE_EMPLOYEE)
            ->whereIn('permission_id', DB::table('platform_permissions')
                ->where('key', PlatformPermissionService::ACCOUNTS_VIEW)->pluck('id'))
            ->delete();

        $response = $this->getDetail('classifications');

        $response->assertStatus(403)->assertJsonPath('code', 'forbidden');
        $this->assertNull($response->json('record'));
        $this->assertNull($response->json('users'));
        $this->assertStringNotContainsString('شركة الشام', (string) $response->getContent());
    }

    public function test_a_missing_record_is_a_404_the_client_can_map(): void
    {
        $this->loginAs(User::ROLE_ADMIN);

        $this->getJson('/api/accounts/master-data/admin/classifications/999999')
            ->assertStatus(404)
            ->assertJsonPath('code', 'target_not_found');
    }

    // ---- Structural guarantees ---------------------------------------------

    public function test_children_is_an_array_at_every_level_including_the_leaf(): void
    {
        $this->loginAs(User::ROLE_ADMIN);

        $this->assertSame(['المدير محمد'], array_column($this->getDetail('classifications')->json('children'), 'name'));
        $this->assertSame(['مدرسة الزهور'], array_column($this->getDetail('entities')->json('children'), 'name'));
        // A distribution place has no children — an empty array, never null.
        $leaf = $this->getDetail('distribution-places')->json('children');
        $this->assertIsArray($leaf);
        $this->assertSame([], $leaf);
    }

    #[DataProvider('levels')]
    public function test_the_withheld_flags_are_real_json_booleans(string $level): void
    {
        $this->loginAs(User::ROLE_ADMIN);

        $decoded = json_decode((string) $this->getDetail($level)->getContent(), true);

        $this->assertIsBool($decoded['users_withheld']);
        $this->assertIsBool($decoded['intake_withheld']);
        foreach ($decoded['capabilities'] as $key => $value) {
            $this->assertIsBool($value, "capabilities.{$key} must be a JSON boolean.");
        }
    }

    public function test_the_assign_and_revoke_endpoints_answer_with_the_same_users_map(): void
    {
        // The detail page feeds these straight back into the same component, so
        // a bare list here would reintroduce the crash after a single click.
        $admin = $this->loginAs(User::ROLE_ADMIN);
        $this->grantExplicit($admin, PlatformPermissionService::ACCOUNTS_SCOPE_GRANTS_MANAGE);
        $target = User::factory()->create(['email' => 'assignee@example.test']);

        $assigned = $this->postJson(
            "/api/accounts/master-data/admin/classifications/{$this->shams->id}/users",
            ['user_id' => $target->id],
        )->assertOk();
        $this->assertIsArray($assigned->json('users.direct'));
        $this->assertIsArray($assigned->json('users.inherited'));
        $this->assertSame(['assignee@example.test'], array_column($assigned->json('users.direct'), 'email'));

        $revoked = $this->json(
            'DELETE',
            "/api/accounts/master-data/admin/classifications/{$this->shams->id}/users",
            ['user_id' => $target->id],
        )->assertOk();
        $this->assertStringNotContainsString('"users":[]', (string) $revoked->getContent());
        $this->assertStringContainsString('"users":{"direct":[],"inherited":[]}', (string) $revoked->getContent());
    }

    // ---- helpers ------------------------------------------------------------

    /** @param array<string,mixed>|null $payload */
    private function assertContractShape(?array $payload, string $level): void
    {
        $this->assertIsArray($payload);
        $this->assertSame(self::REQUIRED_KEYS, array_keys($payload), 'Exact top-level key set for '.$level);

        $this->assertIsArray($payload['record']);
        $this->assertArrayHasKey('id', $payload['record']);
        $this->assertIsArray($payload['children']);
        $this->assertIsArray($payload['users']);
        $this->assertArrayHasKey('direct', $payload['users']);
        $this->assertArrayHasKey('inherited', $payload['users']);
        $this->assertIsArray($payload['users']['direct']);
        $this->assertIsArray($payload['users']['inherited']);
        $this->assertIsBool($payload['users_withheld']);
        $this->assertIsBool($payload['intake_withheld']);
        $this->assertIsArray($payload['capabilities']);
        $this->assertNotSame([], $payload['capabilities'], 'capabilities is a map and is never empty.');
        // A list, always — the page maps over it without checking. `[]` here is
        // a JSON array in both PHP and the client, which is the one shape that
        // cannot become `undefined.map`.
        $this->assertIsArray($payload['shareable_places']);
        $this->assertTrue(
            array_is_list($payload['shareable_places']),
            'shareable_places is a list, never a map.',
        );

        if ($payload['intake'] !== null) {
            $this->assertIsArray($payload['intake']);
        }
    }

    private function getDetail(string $level): TestResponse
    {
        $id = match ($level) {
            'classifications' => $this->shams->id,
            'entities' => $this->entity->id,
            default => $this->place->id,
        };

        return $this->getJson("/api/accounts/master-data/admin/{$level}/{$id}");
    }

    /** @param array<string,int> $target exactly one of classification_id|entity_id|distribution_place_id */
    private function grantScope(User $user, array $target): void
    {
        (new UserScopeGrant)->forceFill($target + ['user_id' => $user->id, 'granted_at' => now()])->save();
    }

    private function grantExplicit(User $user, string $permission): void
    {
        app(PlatformPermissionService::class)->bootstrapGrant($user, $permission, new GrantExplicitPermissionCommand);
    }

    private function loginAs(string $role): User
    {
        $user = User::factory()->create([
            'role' => $role,
            'is_admin' => $role === User::ROLE_ADMIN,
            'password' => 'CorrectHorse99',
        ]);
        $svc = app(TwoFactorService::class);
        $payload = $svc->beginSetup($user);
        $svc->confirmSetup($user, $this->totpCodeFor($payload['secret']));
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
            $buf = ($buf << 5) | (int) strpos($alphabet, $b32[$i]);
            $bits += 5;
            if ($bits >= 8) {
                $bits -= 8;
                $out .= chr(($buf >> $bits) & 0xFF);
            }
        }
        $h = hash_hmac('sha1', pack('N*', 0).pack('N*', (int) floor(time() / 30)), $out, true);
        $offset = ord($h[strlen($h) - 1]) & 0x0F;
        $value = ((ord($h[$offset]) & 0x7F) << 24) | ((ord($h[$offset + 1]) & 0xFF) << 16)
            | ((ord($h[$offset + 2]) & 0xFF) << 8) | (ord($h[$offset + 3]) & 0xFF);

        return str_pad((string) ($value % 1000000), 6, '0', STR_PAD_LEFT);
    }
}
