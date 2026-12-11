<?php

declare(strict_types=1);

namespace Tests\Feature\Platform;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Auth\Services\TwoFactorService;
use App\Platform\Console\GrantExplicitPermissionCommand;
use App\Platform\Workspace\WorkspaceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * The navigation contract.
 *
 * The menu is not the security boundary — every route is authorised again
 * server-side — but it is the promise the platform makes about what a person
 * can do, and a promise that offers a link which 403s is worse than no link.
 * So these check both halves: that each role is offered what it may use, and
 * that it is offered nothing it may not.
 */
final class WorkspaceNavigationTest extends TestCase
{
    use RefreshDatabase;

    private Classification $classification;

    protected function setUp(): void
    {
        parent::setUp();

        $this->classification = Classification::create(['name' => 'تصنيف أ']);
    }

    // ---- who gets what ----------------------------------------------------------

    public function test_an_unverified_session_cannot_read_a_workspace(): void
    {
        $this->getJson('/api/platform/workspace')->assertStatus(401);
    }

    public function test_an_admin_keeps_its_administration_navigation(): void
    {
        $this->login(User::ROLE_ADMIN, isAdmin: true);

        $keys = $this->navigationKeys();

        $this->assertSame(WorkspaceService::WORKSPACE_ADMIN, $this->workspace()['key']);
        foreach (['users', 'audit', 'analytics', 'intake', 'accounts', 'extensions_admin'] as $expected) {
            $this->assertContains($expected, $keys);
        }
        // The Phase 2 identity workspaces are reachable from the menu now.
        $this->assertContains('senders', $keys);
        $this->assertContains('supervisor_identities', $keys);
    }

    public function test_an_employee_gets_operational_entries_and_no_administration(): void
    {
        $this->login(User::ROLE_EMPLOYEE);

        $keys = $this->navigationKeys();

        $this->assertSame(WorkspaceService::WORKSPACE_STAFF, $this->workspace()['key']);
        $this->assertContains('accounts', $keys);
        $this->assertContains('senders', $keys);
        $this->assertContains('security', $keys);
        // Every one of these would only ever 403 for an employee.
        foreach (['users', 'audit', 'analytics', 'intake', 'supervisor_identities', 'extensions_admin'] as $forbidden) {
            $this->assertNotContains($forbidden, $keys);
        }
    }

    public function test_the_plan_page_is_offered_only_to_a_named_permission_holder(): void
    {
        $employee = $this->login(User::ROLE_EMPLOYEE);
        $this->assertNotContains('plan_catalog', $this->navigationKeys());

        app(PlatformPermissionService::class)->bootstrapGrant(
            $employee->fresh(), PlatformPermissionService::PLANS_MANAGE, new GrantExplicitPermissionCommand,
        );

        $entry = collect($this->workspace()['navigation'])->firstWhere('key', 'plan_catalog');
        $this->assertSame('/admin/plans', $entry['href']);
        $this->assertSame('nav_plan_catalog', $entry['label']);
    }

    public function test_a_supervisor_gets_exactly_its_approved_navigation(): void
    {
        $this->supervisor();

        $workspace = $this->workspace();

        $this->assertSame(WorkspaceService::WORKSPACE_SUPERVISOR, $workspace['key']);
        // Exactly this, in this order. `dashboard` joined it on 2026-09-25: it
        // was left out while the dashboard carried only platform statistics
        // ("nothing a summary page would tell a supervisor"), and the home page
        // is now the operations dashboard for their one Classification. The
        // HOME below is unchanged — they still land on the accounts page.
        //
        // `requests` is the approvals entry — Phase 4 folded the supervisor's
        // own approvals page into the unified Request Center, so the label
        // still reads الطلبات والموافقات and the destination is now shared.
        // Reordered when sections were introduced: requests now precede
        // accounts because الطلبات is the section a supervisor came for, and
        // `security` moved into حسابي at the end. Same five entries, same five
        // destinations — SidebarStructureTest asserts nothing was gained or
        // lost, and this asserts the order that replaced the old one.
        $this->assertSame(
            ['dashboard', 'requests', 'accounts', 'hierarchy', 'senders', 'security'],
            array_column($workspace['navigation'], 'key'),
        );
        $this->assertSame('nav_approvals', $workspace['navigation'][1]['label']);
        $this->assertSame('/tools/accounts', $workspace['home']);
    }

    public function test_billing_gets_no_forbidden_entry_and_says_why(): void
    {
        $this->login(User::ROLE_BILLING);

        $workspace = $this->workspace();
        $keys = array_column($workspace['navigation'], 'key');

        $this->assertSame(WorkspaceService::WORKSPACE_BILLING, $workspace['key']);
        /*
         * Phase 4 gave billing its Request Center; أجهزتي joined it because the
         * Starlink supplier is a billing account and installs the billing
         * extension through the ordinary pairing flow. The capability and the
         * route permission were already there — `platform.paired-devices.manage`
         * is in `BILLING_ALLOWED` and every paired-device route checks it — and
         * only the link was missing, so the real supplier could not reach the
         * page that mints their code.
         *
         * Still an exact set, and deliberately: this assertion is what makes a
         * future addition to the smallest workspace on the platform a decision
         * somebody had to write down. Everything absent is outside the
         * allow-list and would answer 403.
         */
        //
        // `dashboard` joined it on 2026-09-25 — the activation workflow in
        // aggregate, counts only — and is offered only to a billing account
        // that processes activations or holds a supplier ledger scope. The
        // home is still the Request Center.
        $this->assertSame(['dashboard', 'requests', 'devices', 'security'], $keys);
        $this->assertSame('/requests', $workspace['home']);
        $this->assertNull($workspace['notice']);
        foreach (['accounts', 'hierarchy', 'users', 'senders', 'excel_lab', 'intake'] as $forbidden) {
            $this->assertNotContains($forbidden, $keys);
        }
        $this->assertFalse($workspace['capabilities']['can_view_accounts']);
        $this->assertFalse($workspace['capabilities']['can_export']);
    }

    public function test_a_sender_gets_no_accounts_or_export_navigation(): void
    {
        $entity = new Entity;
        $entity->forceFill(['classification_id' => $this->classification->id, 'name' => 'جهة'])->save();
        $user = $this->login(User::ROLE_SENDER);
        $this->grant($user, ['entity_id' => $entity->id]);

        $workspace = $this->workspace();

        // Phase 6 gave a sender its own three pages, so the workspace is no
        // longer the bare minimum. What it must still be is *only* those pages:
        // the forbidden half of this assertion is unchanged and is what the
        // test is for.
        $this->assertSame(WorkspaceService::WORKSPACE_SENDER, $workspace['key']);
        // `dashboard` joined on 2026-09-25: their own requests and their own
        // Entities' devices, in aggregate. Home is unchanged.
        $this->assertSame(['dashboard', 'requests', 'my_entity', 'security'], array_column($workspace['navigation'], 'key'));
        $this->assertSame('/requests', $workspace['home']);

        foreach (['accounts', 'excel_lab', 'users', 'intake', 'senders', 'hierarchy', 'audit', 'analytics'] as $forbidden) {
            $this->assertNotContains($forbidden, array_column($workspace['navigation'], 'key'));
        }
        $this->assertFalse($workspace['capabilities']['can_view_accounts']);
        $this->assertFalse($workspace['capabilities']['can_export']);
        $this->assertFalse($workspace['capabilities']['can_import']);
        $this->assertFalse($workspace['capabilities']['can_approve']);
        $this->assertFalse($workspace['capabilities']['can_reject']);
        $this->assertFalse($workspace['capabilities']['can_manage_senders']);
    }

    public function test_a_sender_is_offered_the_request_form_only_once_the_rollout_is_on(): void
    {
        $entity = new Entity;
        $entity->forceFill(['classification_id' => $this->classification->id, 'name' => 'جهة'])->save();
        $user = $this->login(User::ROLE_SENDER);
        $this->grant($user, ['entity_id' => $entity->id]);

        // Off: reading your own entity and your own requests still works, but
        // there is no page offering a request the API would refuse.
        $off = $this->workspace();
        $this->assertNotContains('new_request', array_column($off['navigation'], 'key'));
        $this->assertFalse($off['capabilities']['can_submit_request']);
        $this->assertSame('sender_submission_pending', $off['notice']);

        config()->set('starlink_intake.entity_bound.enabled', true);

        $on = $this->workspace();
        $this->assertSame(
            ['dashboard', 'new_request', 'requests', 'my_entity', 'security'],
            array_column($on['navigation'], 'key'),
        );
        $this->assertSame('/requests/new', $on['home']);
        $this->assertTrue($on['capabilities']['can_submit_request']);
        $this->assertNull($on['notice']);
    }

    // ---- failing closed ------------------------------------------------------------

    public function test_a_disabled_user_receives_no_operational_navigation(): void
    {
        $user = $this->supervisor();
        $user->forceFill(['disabled_at' => now()])->save();

        // Drop the guard's cached instance so the request resolves the user
        // from the database, as a real one does.
        app('auth')->forgetGuards();

        // A disabled account is refused at the door; if it ever reached the
        // service it would still get the safe minimum.
        $this->getJson('/api/platform/workspace')->assertStatus(401);

        $workspace = app(WorkspaceService::class)->for($user->fresh());
        $this->assertSame(WorkspaceService::WORKSPACE_MINIMAL, $workspace['key']);
        $this->assertSame('account_disabled', $workspace['notice']);
    }

    public function test_a_supervisor_with_no_assignment_gets_the_safe_minimum(): void
    {
        $this->login(User::ROLE_CLASSIFICATION_SUPERVISOR);

        $workspace = $this->workspace();

        // Its pages would resolve to zero rows anyway. A menu of empty screens
        // is a worse answer than a clear one.
        $this->assertSame(WorkspaceService::WORKSPACE_MINIMAL, $workspace['key']);
        $this->assertSame('assignment_invalid', $workspace['notice']);
    }

    public function test_a_supervisor_with_two_assignments_gets_the_safe_minimum(): void
    {
        $user = $this->supervisor();
        $second = Classification::create(['name' => 'تصنيف ب']);
        $this->grant($user, ['classification_id' => $second->id]);

        $this->assertSame('assignment_invalid', $this->workspace()['notice']);
    }

    public function test_a_supervisor_on_a_deactivated_classification_gets_the_safe_minimum(): void
    {
        $this->supervisor();
        $this->classification->forceFill(['is_active' => false])->save();

        $this->assertSame(WorkspaceService::WORKSPACE_MINIMAL, $this->workspace()['key']);
    }

    // ---- the menu matches the doors ---------------------------------------------------

    public function test_every_navigation_href_resolves_to_a_real_spa_route(): void
    {
        // A menu entry pointing at nothing is a 404 with extra steps. The SPA
        // serves its own routes, so this checks the shape rather than the
        // router: absolute path, no query, no interpolation left behind.
        foreach ([User::ROLE_ADMIN, User::ROLE_EMPLOYEE, User::ROLE_BILLING] as $role) {
            $user = $this->login($role, isAdmin: $role === User::ROLE_ADMIN, email: $role.'@nav.test');
            foreach (app(WorkspaceService::class)->for($user)['navigation'] as $item) {
                $this->assertMatchesRegularExpression('#^/[a-z0-9/\-]*$#', $item['href'], $item['key']);
                $this->assertNotSame('', $item['label']);
                $this->assertNotSame('', $item['key']);
            }
        }
    }

    public function test_the_spa_shell_serves_every_navigation_path(): void
    {
        // The SPA is served by a catch-all; if a supervisor's paths were not
        // covered by it, the menu would hand out browser 404s.
        $user = $this->supervisor();
        foreach (app(WorkspaceService::class)->for($user)['navigation'] as $item) {
            $this->assertNotNull(
                Route::getRoutes()->match(
                    Request::create($item['href'], 'GET')
                ),
                $item['href'].' is not served',
            );
        }
    }

    public function test_capabilities_are_booleans_not_permission_names(): void
    {
        $this->supervisor();

        foreach ($this->workspace()['capabilities'] as $key => $value) {
            $this->assertIsBool($value, $key);
            $this->assertStringStartsWith('can_', $key);
            // A permission key would look like `starlink-accounts.view`.
            $this->assertStringNotContainsString('.', $key);
        }
    }

    public function test_the_payload_carries_no_permission_keys_or_role_authority(): void
    {
        $this->supervisor();

        $body = (string) $this->getJson('/api/platform/workspace')->assertOk()->getContent();

        foreach (['starlink-accounts.', 'master-data.', 'senders.manage', 'platform.permissions'] as $leak) {
            $this->assertStringNotContainsString($leak, $body);
        }
    }

    // ---- fixtures ---------------------------------------------------------------------

    /**
     * There is one bulk-import entry point, and it is not in the menu.
     *
     * This replaced a test asserting that a second menu line — «استيراد /
     * مزامنة حسابات Excel» — appeared for somebody holding both the data-entry
     * permission and global account visibility. That line existed because there
     * were two importers, and it made the operator pick between them. Excel and
     * CSV now enter through the same panel inside «حسابات ستارلينك», so the
     * line is gone for everybody, including the people who used to see it.
     *
     * The entry it shared a method with must still appear, or this test would
     * pass because the whole branch stopped working.
     */
    public function test_there_is_no_second_import_entry_for_anybody(): void
    {
        $service = app(PlatformPermissionService::class);

        $employee = $this->login(User::ROLE_EMPLOYEE, email: 'excel-none@nav.test');
        $this->assertNotContains('web_excel_import', $this->navigationKeys());

        // The actor who used to see it: both keys, and still no second line.
        $operator = $this->login(User::ROLE_EMPLOYEE, email: 'excel-both@nav.test');
        $service->bootstrapGrant(
            $operator,
            PlatformPermissionService::ACTIVATION_DATA_ENTRY_MANAGE,
            new GrantExplicitPermissionCommand,
        );
        $this->assertNotContains('web_excel_import', $this->navigationKeys());

        // The control: the data-entry entry is still offered to them.
        $this->assertContains('activation_data_entry', $this->navigationKeys());
        unset($employee);
    }

    private function workspace(): array
    {
        return $this->getJson('/api/platform/workspace')->assertOk()->json('workspace');
    }

    /** @return list<string> */
    private function navigationKeys(): array
    {
        return array_column($this->workspace()['navigation'], 'key');
    }

    private function supervisor(): User
    {
        $user = $this->login(User::ROLE_CLASSIFICATION_SUPERVISOR);
        $this->grant($user, ['classification_id' => $this->classification->id]);

        return $user->fresh();
    }

    /** @param array<string,int> $target */
    private function grant(User $user, array $target): void
    {
        (new UserScopeGrant)->forceFill($target + ['user_id' => $user->id, 'granted_at' => now()])->save();
    }

    public function test_the_menu_never_offers_a_module_that_is_not_mounted(): void
    {
        // Excel Lab is unmounted in production and mounted under phpunit, so the
        // straightforward version of this test would assert whichever happens to
        // be true here and prove nothing about the other.
        //
        // What is actually promised is narrower and holds in both states: an
        // entry appears only when its routes exist. Suspending a module by
        // dropping its manifest must take the menu with it, or a user is offered
        // a page whose API answers 404.
        $admin = $this->login('admin', isAdmin: true);

        $workspace = app(WorkspaceService::class)->for($admin->fresh());
        $keys = array_column($workspace['navigation'], 'key');

        $mounted = Route::has('excel-lab.api.job.my-list');

        $this->assertSame(
            $mounted,
            in_array('excel_lab', $keys, true),
            $mounted
                ? 'Excel Lab is mounted but missing from the menu'
                : 'the menu offers Excel Lab while the module is unmounted, so the page would 404',
        );
        $this->assertSame($mounted, in_array('excel_lab_admin', $keys, true));
    }

    private function login(string $role, bool $isAdmin = false, ?string $email = null): User
    {
        $user = User::factory()->create([
            'email' => $email ?? $role.'@workspace.test',
            'password' => 'CorrectHorse99',
        ]);
        $user->forceFill(['role' => $role, 'is_admin' => $isAdmin])->save();

        $service = app(TwoFactorService::class);
        $payload = $service->beginSetup($user);
        $service->confirmSetup($user, $this->totpCodeFor($payload['secret']));

        $user = $user->fresh();
        $this->actingAs($user);
        $this->withSession(['2fa_verified_at' => time()]);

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
