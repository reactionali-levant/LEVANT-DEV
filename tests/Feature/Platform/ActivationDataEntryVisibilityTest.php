<?php

declare(strict_types=1);

namespace Tests\Feature\Platform;

use App\Models\User;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Auth\Services\TwoFactorService;
use App\Platform\Console\GrantExplicitPermissionCommand;
use App\Platform\Workspace\WorkspaceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * «استكمال بيانات التفعيل» is reached by holding the key, not by being an admin.
 *
 * The defect this fixes: `accounts.activation-data-entry.manage` is
 * EXPLICIT_ONLY and granted per person, the endpoint reads exactly that key —
 * and the menu entry was written inline in the admin workspace alone. So the
 * owner granted it to an employee, the API would have answered, and the person
 * saw nothing: no sidebar line, and the SPA route guard (`RequireWorkspaceEntry
 * entry="activation_data_entry"`) redirects anybody whose workspace payload has
 * no such entry. The grant authorised an API nobody could navigate to.
 *
 * Three surfaces have to agree, so all three are asserted here from the one
 * permission: the workspace payload the sidebar renders, the navigation key the
 * route guard consumes, and the endpoint itself.
 *
 * The sidebar and the SPA route are courtesies, never the boundary — the
 * endpoint is checked again server-side for every case below, including the
 * ones where the menu is empty.
 */
final class ActivationDataEntryVisibilityTest extends TestCase
{
    use RefreshDatabase;

    private const PERMISSION = PlatformPermissionService::ACTIVATION_DATA_ENTRY_MANAGE;

    private const NAV_KEY = 'activation_data_entry';

    private const ENDPOINT = '/api/accounts/activation-data-entry';

    // ---- the production case ---------------------------------------------------

    public function test_an_employee_with_the_explicit_permission_gets_the_page_and_the_api(): void
    {
        $employee = $this->login(User::ROLE_EMPLOYEE);
        $this->grantExplicit($employee);

        $workspace = $this->workspace();

        // 1. The sidebar. It renders exactly this payload — key, label and
        //    destination — so asserting the item is asserting the menu line.
        $item = $this->entry($workspace);
        $this->assertNotNull($item, 'the employee was granted the permission and still has no menu entry');
        $this->assertSame('nav_activation_data_entry', $item['label']);
        $this->assertSame('/activation-data-entry', $item['href']);
        $this->assertSame(WorkspaceService::SECTION_ACCOUNTS, $item['section']);

        // 2. The frontend route. `RequireWorkspaceEntry` admits on the presence
        //    of this key and redirects home without it.
        $this->assertContains(self::NAV_KEY, $this->keys($workspace));

        // 3. The endpoint, which is the actual boundary.
        $this->getJson(self::ENDPOINT)->assertOk()->assertJsonStructure(['tasks', 'status']);
    }

    public function test_the_owners_grant_command_is_enough_on_its_own(): void
    {
        // The exact production sequence: the owner runs the artisan command
        // against an existing employee, and nothing else happens — no role
        // change, no second grant, no re-seed.
        $employee = $this->login(User::ROLE_EMPLOYEE, email: 'granted@visibility.test');

        $this->artisan('platform:grant-explicit-permission', [
            'target' => 'granted@visibility.test',
            'permission' => self::PERMISSION,
            '--force' => true,
        ])->assertExitCode(0);

        $this->assertContains(self::NAV_KEY, $this->keys());
        $this->getJson(self::ENDPOINT)->assertOk();
        // The role is untouched: this is not an employee who became an admin.
        $this->assertSame(User::ROLE_EMPLOYEE, $employee->fresh()->role);
        $this->assertFalse((bool) $employee->fresh()->is_admin);
    }

    public function test_the_grant_takes_effect_without_a_new_session(): void
    {
        // Nothing caches this. The permission is read from the database on every
        // `allows()` call and the workspace is computed per request, so the same
        // signed-in session sees the entry appear as soon as the row exists —
        // the user reloads the page, they do not sign out and in.
        $employee = $this->login(User::ROLE_EMPLOYEE);

        $this->assertNotContains(self::NAV_KEY, $this->keys());
        $this->getJson(self::ENDPOINT)->assertStatus(403);

        $this->grantExplicit($employee);

        $this->assertContains(self::NAV_KEY, $this->keys());
        $this->getJson(self::ENDPOINT)->assertOk();
    }

    public function test_revoking_the_permission_takes_the_page_away_again(): void
    {
        $employee = $this->login(User::ROLE_EMPLOYEE);
        $this->grantExplicit($employee);
        $this->assertContains(self::NAV_KEY, $this->keys());

        $this->revokeExplicit($employee);

        $this->assertNotContains(self::NAV_KEY, $this->keys());
        $this->getJson(self::ENDPOINT)->assertStatus(403);
    }

    // ---- and nobody else -------------------------------------------------------

    public function test_an_employee_without_the_permission_is_refused_everywhere(): void
    {
        $this->login(User::ROLE_EMPLOYEE);

        $this->assertNotContains(self::NAV_KEY, $this->keys());
        $this->getJson(self::ENDPOINT)->assertStatus(403);
    }

    public function test_granting_one_employee_gives_nothing_to_another(): void
    {
        $granted = $this->newUser(User::ROLE_EMPLOYEE, 'holder@visibility.test');
        $this->grantExplicit($granted);

        $this->login(User::ROLE_EMPLOYEE, email: 'bystander@visibility.test');

        $this->assertNotContains(self::NAV_KEY, $this->keys());
        $this->getJson(self::ENDPOINT)->assertStatus(403);
    }

    public function test_an_admin_without_the_permission_is_refused_too(): void
    {
        // The control for the whole fix: being an admin was never the rule, and
        // making the employee case work must not quietly restore a role check.
        $this->login(User::ROLE_ADMIN, isAdmin: true);

        $this->assertNotContains(self::NAV_KEY, $this->keys());
        $this->getJson(self::ENDPOINT)->assertStatus(403);
    }

    public function test_an_admin_with_the_permission_keeps_the_page(): void
    {
        $admin = $this->login(User::ROLE_ADMIN, isAdmin: true);
        $this->grantExplicit($admin);

        $this->assertContains(self::NAV_KEY, $this->keys());
        $this->getJson(self::ENDPOINT)->assertOk();
    }

    public function test_a_disabled_holder_loses_the_page(): void
    {
        $employee = $this->newUser(User::ROLE_EMPLOYEE, 'disabled@visibility.test');
        $this->grantExplicit($employee);
        $employee->forceFill(['disabled_at' => now()])->save();

        $workspace = app(WorkspaceService::class)->for($employee->fresh());

        $this->assertSame(WorkspaceService::WORKSPACE_MINIMAL, $workspace['key']);
        $this->assertNotContains(self::NAV_KEY, $this->keys($workspace));
    }

    public function test_billing_is_refused_even_holding_a_grant_row(): void
    {
        // Billing is a requests-only allow-list, and this key is not on it. The
        // row can exist; `allows()` still says no, and it is the permission
        // service that says so rather than a role check in the workspace.
        $billing = $this->login(User::ROLE_BILLING);
        DB::table('platform_user_permissions')->insert([
            'user_id' => $billing->id,
            'permission_id' => DB::table('platform_permissions')->where('key', self::PERMISSION)->value('id'),
            'granted_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->assertFalse(app(PlatformPermissionService::class)->allows($billing->fresh(), self::PERMISSION));
        $this->assertNotContains(self::NAV_KEY, $this->keys());
        $this->getJson(self::ENDPOINT)->assertStatus(403);
    }

    // ---- fixtures ---------------------------------------------------------------

    /** @return array<string,mixed> */
    private function workspace(): array
    {
        return $this->getJson('/api/platform/workspace')->assertOk()->json('workspace');
    }

    /**
     * @param  array<string,mixed>|null  $workspace
     * @return list<string>
     */
    private function keys(?array $workspace = null): array
    {
        return array_column(($workspace ?? $this->workspace())['navigation'], 'key');
    }

    /**
     * @param  array<string,mixed>  $workspace
     * @return array<string,string>|null
     */
    private function entry(array $workspace): ?array
    {
        foreach ($workspace['navigation'] as $item) {
            if ($item['key'] === self::NAV_KEY) {
                return $item;
            }
        }

        return null;
    }

    private function grantExplicit(User $user): void
    {
        // The real bootstrap path the artisan command uses, not a hand-written
        // row: a fixture that inserts differently proves nothing about what the
        // owner actually ran.
        app(PlatformPermissionService::class)->bootstrapGrant(
            $user->fresh(),
            self::PERMISSION,
            new GrantExplicitPermissionCommand,
        );
    }

    private function revokeExplicit(User $user): void
    {
        $actor = $this->newUser(User::ROLE_ADMIN, 'revoker@visibility.test', isAdmin: true);
        app(PlatformPermissionService::class)->bootstrapGrant(
            $actor->fresh(),
            PlatformPermissionService::PERMISSIONS_MANAGE,
            new GrantExplicitPermissionCommand,
        );

        $this->assertTrue(
            app(PlatformPermissionService::class)->revokeExplicitPermission($actor->fresh(), $user->fresh(), self::PERMISSION),
        );
    }

    private function newUser(string $role, string $email, bool $isAdmin = false): User
    {
        $user = User::factory()->create(['email' => $email, 'password' => 'CorrectHorse99']);
        $user->forceFill(['role' => $role, 'is_admin' => $isAdmin])->save();

        return $user->fresh();
    }

    private function login(string $role, bool $isAdmin = false, ?string $email = null): User
    {
        $user = $this->newUser($role, $email ?? $role.'@visibility.test', $isAdmin);

        $service = app(TwoFactorService::class);
        $payload = $service->beginSetup($user);
        $service->confirmSetup($user, $this->totpCodeFor($payload['secret']));

        $user = $user->fresh();
        $this->actingAs($user);
        $this->withSession(['2fa_verified_at' => time()]);
        // The module API is Sanctum-stateful: without a referer from a stateful
        // domain the request never gets a session and every call 401s.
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
        $offset = ord($h[strlen($h) - 1]) & 0x0F;
        $value = ((ord($h[$offset]) & 0x7F) << 24)
            | ((ord($h[$offset + 1]) & 0xFF) << 16)
            | ((ord($h[$offset + 2]) & 0xFF) << 8)
            | (ord($h[$offset + 3]) & 0xFF);

        return str_pad((string) ($value % 1000000), 6, '0', STR_PAD_LEFT);
    }
}
