<?php

declare(strict_types=1);

namespace Tests\Feature\ProviderBilling;

use App\Models\User;
use App\Modules\Accounts\Models\ProviderBillingCapturer;
use App\Modules\Accounts\Models\ProviderInvoiceEvidence;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Console\GrantExplicitPermissionCommand;
use App\Platform\Tokens\Services\PairingService;
use App\Platform\Workspace\WorkspaceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Concerns\EnrolsTwoFactor;
use Tests\TestCase;

/**
 * The internal Finance actor, and the line between a role and a permission.
 *
 * `billing` is the SUPPLIER — external, mailbox-scoped, writes what they paid.
 * `finance` is internal staff who reconcile it. They were one word until now
 * and are opposite ends of the same transaction.
 *
 * The rule this file exists to hold is that **the role is a default bundle and
 * never the boundary**. Two directions have to be true at once, and testing
 * only one of them is how a hidden menu quietly becomes an authorization model:
 *
 *  - a Finance user's navigation carries nothing but their own work;
 *  - a NON-Finance holder of `provider-billing.view` still reaches the API.
 */
final class FinanceRoleAndEvidenceTest extends TestCase
{
    use EnrolsTwoFactor;
    use RefreshDatabase;

    private const UPLOAD = '/api/accounts/provider-billing/evidence';

    private const DATE = '2026-09-18';

    /**
     * When the evidence test runs: the upload window is measured back from
     * today, so on the real clock `DATE` falls out of it in 2028.
     */
    private const NOW = '2026-09-20 12:00:00';

    // ---- the role exists and is assignable ---------------------------------

    public function test_the_finance_role_exists_and_is_assignable(): void
    {
        $this->assertSame('finance', User::ROLE_FINANCE);
        $this->assertContains(User::ROLE_FINANCE, User::ROLES);

        // Not an assignment-scoped role: Finance sees the estate's cost, which
        // is not a branch and has no scope grant to hold.
        $this->assertArrayNotHasKey(User::ROLE_FINANCE, User::ROLE_ASSIGNMENT_COLUMN);
    }

    /**
     * Somebody can actually be MADE finance, through the screens admins use.
     *
     * The role was added to `User::ROLES` and the server validates against that
     * list, so every backend assertion passed while the SPA still offered only
     * employee / billing / admin — the role existed and nobody could be given
     * it without database access. A constant in a PHP file is not a feature.
     *
     * Static on the SPA side because this is about what the option list
     * CONTAINS; the API half below is exercised for real.
     */
    public function test_an_administrator_can_assign_the_role_through_the_ui(): void
    {
        $client = (string) file_get_contents(base_path('resources/js/api/client.ts'));

        $this->assertStringContainsString("| 'finance' |", $client,
            'finance must be in the UserRole union, or the option fails to typecheck');

        /*
         * The boundary moved. This used to pin a hard-coded option list —
         * `{ value: 'finance', label: ... }` in both pages and an
         * ASSIGNABLE_ROLES constant — because the assignable roles were code.
         * Roles are now records (`platform_roles`) and both pages offer what
         * the server lists as active and not an intake identity
         * (`useRoleOptions` → `assignableRoleOptions`). So "finance is
         * offered" is now two facts: the server lists it as assignable, and
         * the pages read the server's list rather than their own.
         */
        foreach (['resources/js/pages/AdminUsersPage.tsx', 'resources/js/pages/AdminUserDetailPage.tsx'] as $page) {
            $source = (string) file_get_contents(base_path($page));
            $this->assertStringContainsString('useRoleOptions(', $source, "{$page} must offer the server's roles");
        }

        $admin = $this->user(User::ROLE_ADMIN);
        $target = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);

        $this->signInFresh($admin);
        $roles = collect($this->getJson('/api/platform/admin/access/roles')->assertOk()->json('roles'))->keyBy('key');
        $this->assertTrue($roles['finance']['is_active'], 'finance is not offered as an active role');
        $this->assertFalse($roles['finance']['is_assignment_role'], 'finance would be filtered out as an intake identity');

        // And the server accepts it, so the option is not offering something
        // the API would refuse.
        $this->patchJson("/api/platform/admin/users/{$target->id}", ['role' => User::ROLE_FINANCE])
            ->assertOk();

        $this->assertSame(User::ROLE_FINANCE, $target->fresh()->role);
    }

    public function test_the_arabic_role_label_is_present(): void
    {
        $catalog = file_get_contents(base_path('resources/js/i18n/ar.ts'));

        foreach (['role_finance', 'role_finance_label', 'invite_role_finance'] as $key) {
            $this->assertMatchesRegularExpression(
                '/'.preg_quote($key, '/').':\s*\'المالية\'/u',
                (string) $catalog,
                "{$key} must render as المالية",
            );
        }
    }

    // ---- the default bundle -------------------------------------------------

    public function test_finance_receives_the_intended_provider_billing_permissions(): void
    {
        $finance = $this->user(User::ROLE_FINANCE);
        $permissions = app(PlatformPermissionService::class);

        $this->assertTrue($permissions->allows($finance, PlatformPermissionService::PROVIDER_BILLING_VIEW));
        $this->assertTrue($permissions->allows($finance, PlatformPermissionService::PROVIDER_BILLING_EVIDENCE_MANAGE));
    }

    /**
     * Capture is the supplier's act and no role carries it.
     *
     * An internal reviewer who could also capture would be both sides of the
     * reconciliation, and the key stays EXPLICIT_ONLY so no seed can hand it to
     * a job title by accident.
     */
    public function test_finance_never_receives_capture(): void
    {
        $finance = $this->user(User::ROLE_FINANCE);

        $this->assertFalse(
            app(PlatformPermissionService::class)
                ->allows($finance, PlatformPermissionService::PROVIDER_BILLING_CAPTURE),
        );
    }

    /**
     * Correcting is a per-person decision, not a job title.
     *
     * The estate already treats its widest-consequence key that way —
     * `starlink-accounts.export` is EXPLICIT_ONLY so that extracting everything
     * is issued to somebody rather than held by a role. Restating a number that
     * was already signed off is the same shape.
     */
    /**
     * Finance NOW receives correction and deletion with the role.
     *
     * This test asserted the opposite until the owner tested the append-only
     * correction against real invoices. The old rule was that restating
     * committed money deserved a named grant per person; the new rule is that
     * fixing a mistyped amount and removing a mistyped row are ordinary
     * workspace actions for the people who reconcile supplier cost all day.
     *
     * What did NOT move is the boundary that matters. Finance's reach is still
     * `provider-billing.view`, and correction and deletion resolve the entry
     * inside that same scope — so the role gained two buttons over the rows it
     * already saw, not one row more.
     */
    public function test_finance_receives_correction_and_deletion_by_default(): void
    {
        $finance = $this->user(User::ROLE_FINANCE);
        $permissions = app(PlatformPermissionService::class);

        $this->assertTrue($permissions->allows($finance, PlatformPermissionService::PROVIDER_BILLING_CORRECT));
        $this->assertTrue($permissions->allows($finance, PlatformPermissionService::PROVIDER_BILLING_DELETE));

        // A named grant on top is still honoured and still redundant — the two
        // are read independently, so neither revokes the other.
        $permissions->bootstrapGrant(
            $finance->fresh(),
            PlatformPermissionService::PROVIDER_BILLING_CORRECT,
            new GrantExplicitPermissionCommand,
        );
        $this->assertTrue($permissions->allows($finance->fresh(), PlatformPermissionService::PROVIDER_BILLING_CORRECT));
    }

    /**
     * @return list<array{0:string}>
     *
     * `admin` left this list when correction and deletion became defaults: an
     * administrator is now seeded the global ledger view as well, because those
     * two actions resolve an entry inside the caller's view scope and an admin
     * with no scope would have been refused every row in the table.
     */
    public static function nonFinanceRoles(): array
    {
        return [['employee'], ['billing'], ['classification_supervisor'], ['sender']];
    }

    /** No other role gained the workspace when the seed ran. */
    #[DataProvider('nonFinanceRoles')]
    public function test_no_other_role_receives_provider_billing_by_default(string $role): void
    {
        $user = $this->user($role);
        $permissions = app(PlatformPermissionService::class);

        $this->assertFalse($permissions->allows($user, PlatformPermissionService::PROVIDER_BILLING_VIEW));
        $this->assertFalse($permissions->allows($user, PlatformPermissionService::PROVIDER_BILLING_EVIDENCE_MANAGE));
        $this->assertFalse($permissions->allows($user, PlatformPermissionService::PROVIDER_BILLING_CAPTURE));
    }

    /**
     * The administrator's seat, and the ledger is no longer part of it.
     *
     * This asserted that an admin holds the global view by role, which was true
     * when it was written and is deliberately no longer so. The ledger is what
     * the company pays its supplier across every classification at once; being
     * an administrator is not the same as being the person who reconciles it,
     * and an access every administrator receives on the day their account is
     * created is not an access anybody decided to give.
     *
     * `.correct` and `.delete` remain role defaults, and a consequence worth
     * stating: without the view grant they resolve no rows, because both endpoints
     * work inside the caller's view SCOPE. An administrator therefore holds them
     * inertly until somebody grants the view by name — coherent, and the reason
     * the rollout is grant-then-deploy rather than the reverse.
     */
    public function test_an_administrator_does_not_hold_the_ledger_by_role(): void
    {
        $admin = $this->user('admin');
        $permissions = app(PlatformPermissionService::class);

        $this->assertFalse($permissions->allows($admin, PlatformPermissionService::PROVIDER_BILLING_VIEW));

        // Still role defaults — they simply reach nothing without a scope.
        $this->assertTrue($permissions->allows($admin, PlatformPermissionService::PROVIDER_BILLING_CORRECT));
        $this->assertTrue($permissions->allows($admin, PlatformPermissionService::PROVIDER_BILLING_DELETE));

        $this->assertFalse($permissions->allows($admin, PlatformPermissionService::PROVIDER_BILLING_CAPTURE));
        $this->assertFalse($permissions->allows($admin, PlatformPermissionService::PROVIDER_BILLING_DIRECT_CAPTURE));
    }

    public function test_a_named_administrator_holds_the_ledger_by_grant(): void
    {
        /*
         * The control. The refusal above would pass just as happily if the key
         * had stopped working for everybody, which is a different and much worse
         * outcome than the one intended.
         */
        $admin = $this->user('admin');
        $permissions = app(PlatformPermissionService::class);
        $permissions->bootstrapGrant(
            $admin,
            PlatformPermissionService::PROVIDER_BILLING_VIEW,
            new GrantExplicitPermissionCommand,
        );

        $this->assertTrue($permissions->allows($admin->fresh(), PlatformPermissionService::PROVIDER_BILLING_VIEW));
    }

    /**
     * The supplier role is refused the workspace twice over.
     *
     * No seeded row, and `BILLING_ALLOWED` refuses every key absent from it
     * before the role table is consulted — so even a mistaken future seed, or a
     * hand-issued grant, would not open it.
     */
    public function test_the_supplier_billing_role_cannot_reach_the_workspace(): void
    {
        $supplier = $this->user(User::ROLE_BILLING);
        $permissions = app(PlatformPermissionService::class);

        $this->assertFalse($permissions->allows($supplier, PlatformPermissionService::PROVIDER_BILLING_VIEW));

        // Even with a row issued by name.
        DB::table('platform_user_permissions')->insert([
            'user_id' => $supplier->id,
            'permission_id' => DB::table('platform_permissions')
                ->where('key', PlatformPermissionService::PROVIDER_BILLING_VIEW)->value('id'),
            'granted_at' => now(),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->assertFalse($permissions->allows($supplier->fresh(), PlatformPermissionService::PROVIDER_BILLING_VIEW));
    }

    // ---- role is NOT authorization ------------------------------------------

    /**
     * The other direction, and the one that matters most.
     *
     * The administrator who was granted `provider-billing.view` by name before
     * the Finance role existed must keep working. Moving the key out of
     * EXPLICIT_ONLY so a role could bundle it would have silently revoked them —
     * the grant row would still be in the database with nothing reading it.
     */
    public function test_an_explicit_grant_still_works_for_a_non_finance_user(): void
    {
        $admin = $this->user(User::ROLE_ADMIN);
        app(PlatformPermissionService::class)->bootstrapGrant(
            $admin->fresh(),
            PlatformPermissionService::PROVIDER_BILLING_VIEW,
            new GrantExplicitPermissionCommand,
        );

        $this->signInVerified($admin->fresh());
        $this->getJson('/api/accounts/provider-billing/entries?month=2026-09')->assertOk();
    }

    public function test_a_finance_user_reaches_the_workspace_api(): void
    {
        $this->signInVerified($this->user(User::ROLE_FINANCE));

        $this->getJson('/api/accounts/provider-billing/entries?month=2026-09')->assertOk();
        $this->getJson('/api/accounts/provider-billing/summary?month=2026-09')->assertOk();
    }

    /**
     * Navigation is a courtesy; the endpoint is the boundary.
     *
     * A Finance user with the role but no permission must be refused by the
     * API — which is what proves the sidebar is not what is deciding.
     */
    public function test_the_api_refuses_a_finance_user_whose_permission_was_revoked(): void
    {
        $finance = $this->user(User::ROLE_FINANCE);

        DB::table('platform_role_permissions')->where('role', User::ROLE_FINANCE)->delete();

        $this->signInVerified($finance->fresh());
        $this->getJson('/api/accounts/provider-billing/entries?month=2026-09')->assertStatus(403);
    }

    // ---- the workspace / sidebar --------------------------------------------

    public function test_finance_navigation_is_narrow(): void
    {
        $workspace = app(WorkspaceService::class)->for($this->user(User::ROLE_FINANCE));

        $this->assertSame(WorkspaceService::WORKSPACE_FINANCE, $workspace['key']);
        $this->assertSame('/tools/provider-billing', $workspace['home']);

        $keys = array_column($workspace['navigation'], 'key');
        $this->assertContains('provider_billing', $keys);

        // Nothing operational. An entry here is a door Finance never opens and
        // a page whose permissions somebody has to keep thinking about.
        foreach ([
            'accounts', 'hierarchy', 'users', 'audit', 'intake', 'requests',
            'senders', 'analytics', 'extensions_admin', 'lookup_bot',
            'system_logs', 'code_requests', 'activation_data_entry', 'devices',
        ] as $unrelated) {
            $this->assertNotContains($unrelated, $keys, "finance nav must not offer {$unrelated}");
        }
    }

    public function test_a_finance_user_without_the_permission_is_told_why(): void
    {
        $finance = $this->user(User::ROLE_FINANCE);
        DB::table('platform_role_permissions')->where('role', User::ROLE_FINANCE)->delete();

        $workspace = app(WorkspaceService::class)->for($finance->fresh());

        $this->assertSame('finance_workspace_pending', $workspace['notice']);
        $this->assertNotContains('provider_billing', array_column($workspace['navigation'], 'key'));
    }

    // ---- finance evidence upload --------------------------------------------

    public function test_finance_uploads_several_invoice_images_from_the_website(): void
    {
        Storage::fake(ProviderInvoiceEvidence::DISK);

        $this->signInFresh($this->user(User::ROLE_FINANCE));

        $this->post(self::UPLOAD, [
            'evidence_date' => self::DATE,
            'images' => [$this->jpeg('a.jpg'), $this->png('b.png')],
        ], ['Accept' => 'application/json'])
            ->assertStatus(201)
            ->assertJsonPath('stored', 2)
            ->assertJsonPath('date', self::DATE);

        $this->assertSame(2, ProviderInvoiceEvidence::query()->count());

        foreach (ProviderInvoiceEvidence::query()->get() as $row) {
            // The billing day comes from the DATE for a Finance upload, which is
            // what lets it share a set with the supplier's day-18 images.
            $this->assertSame(18, $row->billing_day);
            $this->assertSame(64, strlen($row->sha256));
            $this->assertTrue(Storage::disk(ProviderInvoiceEvidence::DISK)->exists($row->disk_path));
        }

        /*
         * The response SHAPE, pinned, because the SPA reads it by key.
         *
         * The first version of the client declared `stored` as the array of
         * rows and rendered `stored.length` — which is `undefined` on a number,
         * so every successful upload reported "undefined صورة مرفوعة". Nothing
         * caught it: the types were hand-written to match a remembered shape,
         * and a hand-written type agrees with itself.
         */
        $body = $this->post(self::UPLOAD, [
            'evidence_date' => self::DATE,
            'images' => [$this->jpeg('c.jpg')],
        ], ['Accept' => 'application/json'])->json();

        $this->assertIsInt($body['stored'], 'stored is a COUNT, not the rows');
        $this->assertIsInt($body['duplicates']);
        $this->assertIsArray($body['failed']);
        // A flat list, not a `{count, items}` envelope — the client indexes it
        // directly and a wrapper would read as zero images.
        $this->assertIsArray($body['evidence']);
        $this->assertArrayHasKey('evidence_id', $body['evidence'][0]);
        $this->assertContains($body['outcome'], ['uploaded', 'failed']);
    }

    /** Both sources land in one daily set, which is the point of keying by date. */
    /**
     * A late-month date files under day 28, the way a mailbox does.
     *
     * `BillingAccountKey` folds days 28-31 into 28, because February has no
     * 30th and a mailbox family cannot exist for a day that does not occur every
     * month. Finance derives `billing_day` from the DATE while the supplier
     * derives it from their mailbox key, so the two would file the same
     * September 30th invoice under different days if this clamp were not shared
     * — and the day's evidence set would silently split in two.
     */
    public function test_a_late_month_date_is_clamped_to_the_same_day_a_mailbox_uses(): void
    {
        Storage::fake(ProviderInvoiceEvidence::DISK);

        $this->signInFresh($this->user(User::ROLE_FINANCE));

        $this->post(self::UPLOAD, [
            'evidence_date' => '2026-09-30',
            'images' => [$this->jpeg('late.jpg')],
        ], ['Accept' => 'application/json'])->assertStatus(201);

        $row = ProviderInvoiceEvidence::query()->firstOrFail();

        $this->assertSame(28, $row->billing_day,
            'day 30 must fold to 28, the same value bg.28 resolves to');
        // The DATE is kept exactly. Only the grouping day is clamped — the
        // images still belong to the 30th and are read back by that date.
        $this->assertSame('2026-09-30', $row->evidence_date->toDateString());

        $this->getJson(self::UPLOAD.'?date=2026-09-30')
            ->assertOk()
            ->assertJsonCount(1, 'evidence');
    }

    public function test_supplier_and_finance_evidence_coexist_on_one_date(): void
    {
        $this->travelTo(self::NOW);

        Storage::fake(ProviderInvoiceEvidence::DISK);

        $supplier = $this->supplierWithMailbox('bg.18');
        $token = $supplier->createToken('s', [
            PairingService::TOKEN_ABILITY,
            PairingService::PROVIDER_BILLING_ABILITY,
        ], now()->addDay())->plainTextToken;

        $this->withToken($token)->post('/api/starlink/provider-billing/evidence', [
            'evidence_date' => self::DATE,
            'provider_billing_email' => 'bg-18@example.test',
            'images' => [$this->jpeg('supplier.jpg')],
        ], ['Accept' => 'application/json'])->assertStatus(201);

        $this->signInFresh($this->user(User::ROLE_FINANCE));
        $this->post(self::UPLOAD, [
            'evidence_date' => self::DATE,
            'images' => [$this->png('finance.png')],
        ], ['Accept' => 'application/json'])->assertStatus(201);

        $this->assertSame(2, ProviderInvoiceEvidence::query()->available()->count());
        $this->assertSame(
            [18, 18],
            ProviderInvoiceEvidence::query()->orderBy('id')->pluck('billing_day')->all(),
        );
    }

    public function test_an_unrelated_employee_cannot_upload(): void
    {
        Storage::fake(ProviderInvoiceEvidence::DISK);
        $this->signInFresh($this->user(User::ROLE_EMPLOYEE));

        $this->post(self::UPLOAD, [
            'evidence_date' => self::DATE,
            'images' => [$this->jpeg('a.jpg')],
        ], ['Accept' => 'application/json'])->assertStatus(403);

        $this->assertSame(0, ProviderInvoiceEvidence::query()->count());
    }

    /**
     * Reading the ledger is not writing to it.
     *
     * `provider-billing.view` alone must not upload — otherwise the read key
     * would have quietly become a write key, which is the whole reason
     * `evidence.manage` exists as its own permission.
     */
    public function test_view_alone_cannot_upload(): void
    {
        Storage::fake(ProviderInvoiceEvidence::DISK);

        $viewer = $this->user(User::ROLE_EMPLOYEE);
        app(PlatformPermissionService::class)->bootstrapGrant(
            $viewer->fresh(),
            PlatformPermissionService::PROVIDER_BILLING_VIEW,
            new GrantExplicitPermissionCommand,
        );

        $this->signInFresh($viewer->fresh());

        // Reading works...
        $this->getJson('/api/accounts/provider-billing/entries?month=2026-09')->assertOk();

        // ...writing does not.
        $this->post(self::UPLOAD, [
            'evidence_date' => self::DATE,
            'images' => [$this->jpeg('a.jpg')],
        ], ['Accept' => 'application/json'])->assertStatus(403);

        $this->assertSame(0, ProviderInvoiceEvidence::query()->count());
    }

    /** @return list<array{0:string,1:string}> */
    public static function rejectedUploads(): array
    {
        return [
            'svg named png' => ['logo.png', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'],
            'html named jpg' => ['invoice.jpg', '<html><body><script>fetch("/x")</script></body></html>'],
            'spoofed jpeg header' => ['spoof.jpg', "\xFF\xD8\xFF\xE0".'AAAAAAAAAAAAAAAAAAAA'],
        ];
    }

    #[DataProvider('rejectedUploads')]
    public function test_the_finance_upload_applies_the_same_content_validation(string $name, string $body): void
    {
        Storage::fake(ProviderInvoiceEvidence::DISK);
        $this->signInFresh($this->user(User::ROLE_FINANCE));

        $this->post(self::UPLOAD, [
            'evidence_date' => self::DATE,
            'images' => [UploadedFile::fake()->createWithContent($name, $body)],
        ], ['Accept' => 'application/json'])->assertStatus(422);

        $this->assertSame(0, ProviderInvoiceEvidence::query()->count());
    }

    public function test_a_client_supplied_billing_day_or_path_is_refused(): void
    {
        Storage::fake(ProviderInvoiceEvidence::DISK);
        $this->signInFresh($this->user(User::ROLE_FINANCE));

        foreach (['billing_day' => 6, 'disk_path' => '../../etc/passwd', 'sha256' => 'x',
            'provider_billing_email' => 'bg-6@example.test'] as $key => $value) {
            $this->post(self::UPLOAD, [
                'evidence_date' => self::DATE,
                'images' => [$this->jpeg('a.jpg')],
                $key => $value,
            ], ['Accept' => 'application/json'])->assertStatus(422);
        }

        $this->assertSame(0, ProviderInvoiceEvidence::query()->count());
    }

    public function test_a_finance_upload_is_audited(): void
    {
        Storage::fake(ProviderInvoiceEvidence::DISK);
        $finance = $this->user(User::ROLE_FINANCE);
        $this->signInFresh($finance);

        $this->post(self::UPLOAD, [
            'evidence_date' => self::DATE,
            'images' => [$this->jpeg('a.jpg')],
        ], ['Accept' => 'application/json'])->assertStatus(201);

        $row = DB::table('audit_events')
            ->where('action', 'provider_billing.evidence.uploaded')->latest('id')->first();

        $this->assertNotNull($row);
        $this->assertSame($finance->id, (int) $row->actor_user_id);
    }

    public function test_finance_uploaded_evidence_stays_private(): void
    {
        Storage::fake(ProviderInvoiceEvidence::DISK);
        Storage::fake('public');

        $this->signInFresh($this->user(User::ROLE_FINANCE));
        $this->post(self::UPLOAD, [
            'evidence_date' => self::DATE,
            'images' => [$this->jpeg('a.jpg')],
        ], ['Accept' => 'application/json'])->assertStatus(201);

        $this->assertSame([], Storage::disk('public')->allFiles());

        $row = ProviderInvoiceEvidence::query()->sole();
        $this->assertMatchesRegularExpression(
            '#^provider-invoices/2026/09/2026-09-18/[0-9A-HJKMNP-TV-Z]{26}\.jpg$#',
            $row->disk_path,
        );
    }

    public function test_an_unauthorized_user_still_cannot_download_finance_evidence(): void
    {
        Storage::fake(ProviderInvoiceEvidence::DISK);
        $this->signInFresh($this->user(User::ROLE_FINANCE));
        $this->post(self::UPLOAD, [
            'evidence_date' => self::DATE,
            'images' => [$this->jpeg('a.jpg')],
        ], ['Accept' => 'application/json'])->assertStatus(201);

        $id = ProviderInvoiceEvidence::query()->sole()->public_id;

        $this->signInVerified($this->user(User::ROLE_EMPLOYEE));
        $this->get("/api/accounts/provider-billing/evidence/{$id}/file")->assertStatus(403);
    }

    // ---- helpers -------------------------------------------------------------

    private function user(string $role): User
    {
        return User::factory()->create([
            'role' => $role,
            'is_admin' => $role === User::ROLE_ADMIN,
        ])->fresh();
    }

    private function supplierWithMailbox(string $mailbox): User
    {
        RateLimiter::clear('starlink-pb:1');
        Cache::flush();

        $supplier = $this->user(User::ROLE_EMPLOYEE);
        app(PlatformPermissionService::class)->bootstrapGrant(
            $supplier->fresh(),
            PlatformPermissionService::PROVIDER_BILLING_CAPTURE,
            new GrantExplicitPermissionCommand,
        );
        ProviderBillingCapturer::query()->create([
            'user_id' => $supplier->id, 'billing_account' => $mailbox, 'is_active' => true,
        ]);

        return $supplier->fresh();
    }

    /** The upload route carries `2fa.fresh:15`, so the session needs a recent challenge. */
    private function signInFresh(User $user): void
    {
        $this->signInVerified($user);
        $this->withSession([
            '2fa_verified_at' => time(),
            '2fa_last_verified_at' => time(),
            '2fa_fresh_at' => time(),
        ]);
    }

    private function jpeg(string $name): UploadedFile
    {
        return $this->image($name, static fn ($im, $path) => imagejpeg($im, $path, 90));
    }

    private function png(string $name): UploadedFile
    {
        return $this->image($name, static fn ($im, $path) => imagepng($im, $path));
    }

    private function image(string $name, callable $encode): UploadedFile
    {
        $im = imagecreatetruecolor(40, 40);
        imagefill($im, 0, 0, imagecolorallocate($im, random_int(0, 255), random_int(0, 255), random_int(0, 255)));
        $path = tempnam(sys_get_temp_dir(), 'fin');
        $encode($im, $path);
        imagedestroy($im);

        return new UploadedFile($path, $name, null, null, true);
    }
}
