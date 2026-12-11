<?php

declare(strict_types=1);

namespace Tests\Feature\ProviderBilling;

use App\Models\User;
use App\Modules\Accounts\Models\ProviderBillingCapturer;
use App\Modules\Accounts\Models\ProviderBillingEntry;
use App\Modules\Accounts\Models\ProviderInvoiceEvidence;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Console\GrantExplicitPermissionCommand;
use App\Platform\Workspace\WorkspaceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\Feature\Concerns\EnrolsTwoFactor;
use Tests\TestCase;

/**
 * فواتير المورد belongs to the supplier too, bounded to what they were assigned.
 *
 * The page was built as a Finance workspace and the supplier was left with the
 * extension. That was wrong: the external supplier reconciles their own invoices
 * on the website as part of the ordinary workflow, and they need to upload a
 * day's images from a laptop rather than only from inside Starlink.
 *
 * One page, two scopes, decided on the server:
 *
 *   Finance   `provider-billing.view` — the whole ledger.
 *   Supplier  `provider-billing.capture` plus ACTIVE
 *             `provider_billing_capturers` rows — those mailboxes and nothing
 *             else.
 *
 * No new permission key. The supplier already holds an EXPLICIT_ONLY capture
 * permission and administrator-issued assignments, and those two facts are the
 * financial boundary everywhere else in this feature — inventing
 * `provider-billing.self.view` beside them would add a third thing to grant and
 * a third thing to forget to revoke, without narrowing anything.
 *
 * The assignments are re-read on every request, so revocation lands on the next
 * one. Nothing is cached in the session or trusted from the SPA.
 */
final class SupplierProviderBillingWorkspaceTest extends TestCase
{
    use EnrolsTwoFactor;
    use RefreshDatabase;

    private const ENTRIES = '/api/accounts/provider-billing/entries';

    private const SUMMARY = '/api/accounts/provider-billing/summary';

    private const DAILY = '/api/accounts/provider-billing/daily';

    private const EVIDENCE = '/api/accounts/provider-billing/evidence';

    private const MINE = 'bg.13';

    private const ALSO_MINE = 'bg.18';

    private const FOREIGN = 'bg.19';

    private const MONTH = '2026-09';

    private User $supplier;

    protected function setUp(): void
    {
        parent::setUp();

        $this->supplier = User::factory()->create(['role' => User::ROLE_BILLING]);
        $this->grant($this->supplier, PlatformPermissionService::PROVIDER_BILLING_CAPTURE);
        $this->assign($this->supplier, self::MINE);
        $this->assign($this->supplier, self::ALSO_MINE);
    }

    // ---- 1-2. the page is reachable -----------------------------------------

    public function test_a_supplier_sees_the_provider_billing_item_in_their_workspace(): void
    {
        $keys = $this->navigationKeys($this->supplier);

        $this->assertContains('provider_billing', $keys, 'the supplier cannot reach فواتير المورد');
        $this->assertContains('devices', $keys, 'أجهزتي regressed');
    }

    public function test_a_billing_account_with_no_assignment_sees_no_provider_billing_item(): void
    {
        // Navigation follows the capability, and the capability follows the
        // assignments. A capturer with nothing assigned has nothing to look at.
        $bare = User::factory()->create(['role' => User::ROLE_BILLING]);
        $this->grant($bare, PlatformPermissionService::PROVIDER_BILLING_CAPTURE);

        $this->assertNotContains('provider_billing', $this->navigationKeys($bare));
    }

    public function test_a_supplier_can_open_the_provider_billing_api(): void
    {
        $this->signInVerified($this->supplier);

        $this->getJson(self::ENTRIES.'?month='.self::MONTH)->assertOk();
        $this->getJson(self::SUMMARY.'?month='.self::MONTH)->assertOk();
    }

    // ---- 3-6. the data is scoped server-side ---------------------------------

    public function test_a_supplier_sees_their_own_entries_and_not_a_foreign_one(): void
    {
        $mine = $this->entry(self::MINE, 'ACC-DF-10000001-20002-31');
        $also = $this->entry(self::ALSO_MINE, 'ACC-DF-10000002-20002-31');
        $theirs = $this->entry(self::FOREIGN, 'ACC-DF-90000009-20002-31');

        $this->signInVerified($this->supplier);
        $body = $this->getJson(self::ENTRIES.'?month='.self::MONTH)->assertOk()->json();

        $ids = array_column($body['data'], 'entry_id');
        $this->assertContains($mine->public_id, $ids);
        $this->assertContains($also->public_id, $ids);
        $this->assertNotContains($theirs->public_id, $ids, 'a foreign entry leaked into the supplier view');

        // And the mailbox itself is never named in the payload.
        $this->assertStringNotContainsString(self::FOREIGN, json_encode($body) ?: '');
    }

    public function test_the_monthly_summary_totals_only_the_suppliers_own_money(): void
    {
        $this->entry(self::MINE, 'ACC-DF-10000001-20002-31', '100');
        $this->entry(self::FOREIGN, 'ACC-DF-90000009-20002-31', '500');

        $this->signInVerified($this->supplier);
        $summary = $this->getJson(self::SUMMARY.'?month='.self::MONTH)->assertOk()->json();

        $this->assertSame('100.00', $summary['total_amount_usd'],
            'the foreign entry was counted in the supplier total');
        $this->assertSame(1, $summary['entry_count']);
    }

    public function test_the_daily_breakdown_is_scoped_too(): void
    {
        $this->entry(self::MINE, 'ACC-DF-10000001-20002-31', '100', '2026-09-13');
        $this->entry(self::FOREIGN, 'ACC-DF-90000009-20002-31', '500', '2026-09-13');

        $this->signInVerified($this->supplier);
        $day = $this->getJson(self::DAILY.'?date=2026-09-13')->assertOk()->json();

        $this->assertSame(1, $day['entry_count']);
        $this->assertSame('100.00', $day['grand_total_usd']);
        $this->assertStringNotContainsString(self::FOREIGN, json_encode($day) ?: '');
    }

    /**
     * A crafted filter may narrow the scope and never widen it.
     *
     * The page sends `billing_account` as an ordinary filter. If that value were
     * applied instead of intersected, naming somebody else's mailbox would
     * replace the supplier's scope with it — the filter would become the
     * authorization.
     */
    public function test_a_crafted_billing_account_filter_cannot_widen_the_scope(): void
    {
        $this->entry(self::FOREIGN, 'ACC-DF-90000009-20002-31');

        $this->signInVerified($this->supplier);

        $body = $this->getJson(self::ENTRIES.'?month='.self::MONTH.'&billing_account='.self::FOREIGN)
            ->assertOk()->json();

        $this->assertSame([], $body['data'], 'a filter named a foreign mailbox and returned its rows');
    }

    public function test_a_narrowing_filter_still_works(): void
    {
        // The control: the filter must remain useful inside the supplier's own
        // scope, or "cannot widen" would read as "does not work".
        $mine = $this->entry(self::MINE, 'ACC-DF-10000001-20002-31');
        $this->entry(self::ALSO_MINE, 'ACC-DF-10000002-20002-31');

        $this->signInVerified($this->supplier);
        $body = $this->getJson(self::ENTRIES.'?month='.self::MONTH.'&billing_account='.self::MINE)
            ->assertOk()->json();

        $this->assertSame([$mine->public_id], array_column($body['data'], 'entry_id'));
    }

    /**
     * The export is the bulk path, so it is the one worth pinning.
     *
     * It streams a whole month in one request. If it built its own query instead
     * of going through the scoped one, a supplier would download the estate's
     * entire supplier cost in a single click — the widest possible version of
     * this leak, and the least likely to be noticed.
     */
    public function test_the_export_carries_only_the_suppliers_own_rows(): void
    {
        $this->entry(self::MINE, 'ACC-DF-10000001-20002-31');
        $this->entry(self::FOREIGN, 'ACC-DF-90000009-20002-31');

        $this->signInVerified($this->supplier);

        $response = $this->get('/api/accounts/provider-billing/export?month='.self::MONTH);
        $response->assertOk();

        $path = tempnam(sys_get_temp_dir(), 'pb-export-');
        file_put_contents($path, $response->streamedContent());
        $rows = IOFactory::load($path)->getActiveSheet()->toArray();
        @unlink($path);

        $flat = json_encode($rows) ?: '';
        $this->assertStringContainsString('ACC-DF-10000001-20002-31', $flat);
        $this->assertStringNotContainsString('ACC-DF-90000009-20002-31', $flat,
            'the export leaked a foreign mailbox');
        $this->assertStringNotContainsString(self::FOREIGN, $flat);
    }

    // ---- 7. revocation is immediate ------------------------------------------

    public function test_revoking_an_assignment_removes_visibility_on_the_next_request(): void
    {
        $mine = $this->entry(self::MINE, 'ACC-DF-10000001-20002-31');
        $this->signInVerified($this->supplier);

        $this->assertContains(
            $mine->public_id,
            array_column($this->getJson(self::ENTRIES.'?month='.self::MONTH)->json('data'), 'entry_id'),
        );

        ProviderBillingCapturer::query()
            ->where('user_id', $this->supplier->id)
            ->where('billing_account', self::MINE)
            ->update(['is_active' => false]);

        // Same session, same cookie. Authority is re-read per request.
        $ids = array_column($this->getJson(self::ENTRIES.'?month='.self::MONTH)->json('data'), 'entry_id');
        $this->assertNotContains($mine->public_id, $ids, 'a revoked mailbox survived in the session');
    }

    public function test_losing_every_assignment_closes_the_page(): void
    {
        $this->signInVerified($this->supplier);
        $this->getJson(self::ENTRIES.'?month='.self::MONTH)->assertOk();

        ProviderBillingCapturer::query()->where('user_id', $this->supplier->id)->update(['is_active' => false]);

        $this->getJson(self::ENTRIES.'?month='.self::MONTH)->assertStatus(403);
    }

    // ---- 8-12. evidence -------------------------------------------------------

    public function test_a_supplier_uploads_evidence_from_the_website(): void
    {
        Storage::fake(ProviderInvoiceEvidence::DISK);
        $this->signInFresh($this->supplier);

        $this->post(self::EVIDENCE, [
            // The 13th belongs to bg.13, which this supplier holds.
            'evidence_date' => '2026-09-13',
            'images' => [$this->jpeg('invoice.jpg')],
        ], ['Accept' => 'application/json'])->assertStatus(201);

        $row = ProviderInvoiceEvidence::query()->firstOrFail();
        $this->assertSame(13, $row->billing_day);
        $this->assertSame(64, strlen($row->sha256), 'the digest is still computed');
        $this->assertTrue(Storage::disk(ProviderInvoiceEvidence::DISK)->exists($row->disk_path));
        // Server-generated path, never the uploaded filename.
        $this->assertStringNotContainsString('invoice.jpg', $row->disk_path);
    }

    public function test_a_supplier_cannot_upload_evidence_for_a_foreign_billing_day(): void
    {
        Storage::fake(ProviderInvoiceEvidence::DISK);
        $this->signInFresh($this->supplier);

        // The 19th is bg.19's family. Not this supplier's.
        $this->post(self::EVIDENCE, [
            'evidence_date' => '2026-09-19',
            'images' => [$this->jpeg('foreign.jpg')],
        ], ['Accept' => 'application/json'])->assertStatus(403);

        $this->assertSame(0, ProviderInvoiceEvidence::query()->count());
    }

    public function test_a_supplier_cannot_read_evidence_from_a_foreign_billing_day(): void
    {
        $foreign = $this->evidence('2026-09-19', 19);

        $this->signInVerified($this->supplier);

        $this->getJson(self::EVIDENCE.'?date=2026-09-19')
            ->assertOk()
            ->assertJsonCount(0, 'evidence');

        $this->get(self::EVIDENCE.'/'.$foreign->public_id.'/file')->assertStatus(404);
    }

    public function test_a_supplier_reads_and_downloads_evidence_in_their_own_scope(): void
    {
        Storage::fake(ProviderInvoiceEvidence::DISK);
        $this->signInFresh($this->supplier);

        $this->post(self::EVIDENCE, [
            'evidence_date' => '2026-09-13',
            'images' => [$this->jpeg('mine.jpg')],
        ], ['Accept' => 'application/json'])->assertStatus(201);

        $row = ProviderInvoiceEvidence::query()->firstOrFail();

        $this->getJson(self::EVIDENCE.'?date=2026-09-13')->assertOk()->assertJsonCount(1, 'evidence');
        $this->get(self::EVIDENCE.'/'.$row->public_id.'/file')->assertOk();
    }

    public function test_content_validation_still_applies_to_a_supplier_upload(): void
    {
        Storage::fake(ProviderInvoiceEvidence::DISK);
        $this->signInFresh($this->supplier);

        // An SVG renamed to .png: XML a browser executes, and the format most
        // likely to pass a check written in extensions.
        $svg = UploadedFile::fake()->createWithContent(
            'x.png', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>',
        );

        $this->post(self::EVIDENCE, [
            'evidence_date' => '2026-09-13',
            'images' => [$svg],
        ], ['Accept' => 'application/json'])->assertStatus(422);

        $this->assertSame(0, ProviderInvoiceEvidence::query()->count());
    }

    // ---- 13-14. the supplier gains nothing internal --------------------------

    /**
     * A supplier CAN correct an entry now — inside their own scope only.
     *
     * This asserted a flat 403 while correction was EXPLICIT_ONLY. The owner
     * made it an ordinary workspace action, so the refusal moved from the
     * permission to the SCOPE: a supplier reaches their assigned mailboxes and
     * their own direct captures, and nothing else. The full matrix lives in
     * `SupplierCorrectionDeleteScopeTest`; this keeps the local guarantee that
     * the endpoint still validates its body and still refuses a foreign row.
     */
    public function test_a_supplier_corrects_only_inside_their_own_scope(): void
    {
        $mine = $this->entry(self::MINE, 'ACC-DF-10000001-20002-31');
        $foreign = $this->entry(self::FOREIGN, 'ACC-DF-99999999-90009-91');
        $this->signInFresh($this->supplier);

        // `correction_reason` is not the field name; the endpoint wants
        // `reason`, and a malformed body is still refused.
        $this->postJson("/api/accounts/provider-billing/entries/{$mine->public_id}/corrections", [
            'amount_usd' => '1', 'correction_reason' => 'nope',
        ])->assertStatus(422);

        $this->postJson("/api/accounts/provider-billing/entries/{$mine->public_id}/corrections", [
            'amount_usd' => '1', 'reason' => 'تصحيح',
        ])->assertOk();

        // Somebody else's mailbox is not found, not forbidden — the two answers
        // are collapsed so an id cannot be used to discover foreign payments.
        $this->postJson("/api/accounts/provider-billing/entries/{$foreign->public_id}/corrections", [
            'amount_usd' => '1', 'reason' => 'تصحيح',
        ])->assertStatus(404);
    }

    /**
     * The supplier holds the two row actions and NOT the workspace.
     *
     * `provider-billing.correct` moved out of this list when it became an
     * ordinary action — a supplier fixing their own mistyped amount is the
     * whole point. What stayed out is what actually defines Finance's seat:
     * `provider-billing.view`, the estate-wide read, and
     * `provider-billing.evidence.manage`.
     *
     * The distinction is the safety argument for the whole change. The supplier
     * gained buttons over rows they could already see; they gained no rows.
     */
    public function test_a_supplier_does_not_hold_the_finance_permissions(): void
    {
        $permissions = app(PlatformPermissionService::class);

        foreach ([
            PlatformPermissionService::PROVIDER_BILLING_VIEW,
            PlatformPermissionService::PROVIDER_BILLING_EVIDENCE_MANAGE,
        ] as $key) {
            $this->assertFalse($permissions->allows($this->supplier->fresh(), $key),
                "the supplier gained {$key}");
        }

        // And the two that are deliberately theirs now.
        $this->assertTrue($permissions->allows($this->supplier->fresh(),
            PlatformPermissionService::PROVIDER_BILLING_CORRECT));
        $this->assertTrue($permissions->allows($this->supplier->fresh(),
            PlatformPermissionService::PROVIDER_BILLING_DELETE));
    }

    public function test_a_supplier_never_gains_the_finance_workspace_capabilities(): void
    {
        $capabilities = app(WorkspaceService::class)->for($this->supplier->fresh())['capabilities'];

        // The row actions are on, because they now exist for a supplier and the
        // page needs to draw them. Hiding a button was never the boundary
        // anyway — the endpoint resolves inside this supplier's own scope.
        $this->assertTrue($capabilities['can_correct_provider_billing']);
        $this->assertTrue($capabilities['can_delete_provider_billing']);

        // The Finance workspace itself is still not theirs.
        $this->assertFalse($capabilities['can_manage_provider_billing_evidence']);
        $this->assertFalse($capabilities['can_view_accounts']);
        $this->assertFalse($capabilities['can_export']);
    }

    // ---- 15-16. Finance is untouched -----------------------------------------

    public function test_finance_still_sees_every_mailbox(): void
    {
        $this->entry(self::MINE, 'ACC-DF-10000001-20002-31');
        $this->entry(self::FOREIGN, 'ACC-DF-90000009-20002-31');

        $finance = User::factory()->create(['role' => User::ROLE_FINANCE]);
        $this->signInVerified($finance);

        $body = $this->getJson(self::ENTRIES.'?month='.self::MONTH)->assertOk()->json();

        $this->assertCount(2, $body['data'], 'Finance lost its global view');
    }

    public function test_an_explicit_view_holder_still_sees_every_mailbox(): void
    {
        $this->entry(self::MINE, 'ACC-DF-10000001-20002-31');
        $this->entry(self::FOREIGN, 'ACC-DF-90000009-20002-31');

        $admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_admin' => true]);
        $this->grant($admin, PlatformPermissionService::PROVIDER_BILLING_VIEW);
        $this->signInVerified($admin->fresh());

        $this->assertCount(2, $this->getJson(self::ENTRIES.'?month='.self::MONTH)->json('data'));
    }

    // ---- helpers --------------------------------------------------------------

    private function signInFresh(User $user): void
    {
        $this->signInVerified($user);
        $this->withSession([
            '2fa_verified_at' => time(),
            '2fa_last_verified_at' => time(),
            '2fa_fresh_at' => time(),
        ]);
    }

    /** @return list<string> */
    private function navigationKeys(User $user): array
    {
        return array_map(
            static fn (array $item): string => (string) $item['key'],
            app(WorkspaceService::class)->for($user->fresh())['navigation'],
        );
    }

    /**
     * الرقم reaches the supplier for their own rows, and widens nothing.
     *
     * The number is resolved from `starlink_accounts`, which the supplier has
     * no access to and no scope in. What makes that safe is that it is only
     * ever read to answer a question about an entry the caller already holds —
     * so the assertion that matters is the second one: the foreign mailbox is
     * still absent, and the row count is unchanged by the column's arrival.
     */
    public function test_the_supplier_sees_the_resolved_number_for_their_own_rows_only(): void
    {
        $account = StarlinkAccount::createWithNumber([
            'account_number' => '453', 'device_type' => 'standard',
            'acc_number' => 'ACC-DF-10000001-20002-31',
        ]);
        $mine = $this->entry(self::MINE, 'ACC-DF-10000001-20002-31');
        $mine->forceFill(['starlink_account_id' => $account->id])->save();

        // Somebody else's mailbox, on an account that resolves perfectly well.
        $foreign = StarlinkAccount::createWithNumber([
            'account_number' => '999', 'device_type' => 'standard',
            'acc_number' => 'ACC-DF-99999999-90009-91',
        ]);
        $theirs = $this->entry(self::FOREIGN, 'ACC-DF-99999999-90009-91');
        $theirs->forceFill(['starlink_account_id' => $foreign->id])->save();

        $this->signInFresh($this->supplier);
        $rows = $this->getJson(self::ENTRIES.'?month='.self::MONTH)->assertOk()->json('data');

        $this->assertCount(1, $rows, 'the number field must not pull in a foreign row');
        $this->assertSame('ACC-DF-10000001-20002-31', $rows[0]['acc']);
        $this->assertSame('453', $rows[0]['account_number']);
        $this->assertSame('levent_match', $rows[0]['account_number_source']);
    }

    private function entry(
        string $mailbox,
        string $acc,
        string $amount = '100',
        string $due = '2026-09-13',
    ): ProviderBillingEntry {
        $entry = new ProviderBillingEntry;
        $entry->public_id = (string) Str::ulid();
        $entry->submission_uuid = (string) Str::uuid();
        $entry->acc_snapshot = $acc;
        $entry->billing_account = $mailbox;
        $entry->amount_usd = $amount.'.00';
        $entry->billing_month = self::MONTH;
        $entry->due_date = $due;
        // The day the breakdown groups by. Separate from the invoice date.
        $entry->paid_on = $due;
        $entry->match_state = ProviderBillingEntry::UNMATCHED;
        $entry->recorded_by_user_id = $this->supplier->id;
        $entry->recorded_at = now();
        $entry->save();

        return $entry;
    }

    private function evidence(string $date, int $day): ProviderInvoiceEvidence
    {
        $row = new ProviderInvoiceEvidence;
        $row->public_id = (string) Str::ulid();
        $row->evidence_date = $date;
        $row->billing_day = $day;
        $row->disk_path = 'provider-invoices/2026/09/'.$date.'/'.Str::ulid().'.jpg';
        $row->original_name = 'x.jpg';
        $row->mime = 'image/jpeg';
        $row->bytes = 10;
        $row->sha256 = str_repeat('a', 64);
        $row->uploaded_by_user_id = $this->supplier->id;
        $row->uploaded_at = now();
        $row->save();

        return $row;
    }

    private function jpeg(string $name): UploadedFile
    {
        return UploadedFile::fake()->image($name, 40, 40);
    }

    private function grant(User $user, string $permission): void
    {
        app(PlatformPermissionService::class)->bootstrapGrant(
            $user->fresh(), $permission, new GrantExplicitPermissionCommand,
        );
    }

    private function assign(User $user, string $mailbox): void
    {
        ProviderBillingCapturer::query()->create([
            'user_id' => $user->id,
            'billing_account' => $mailbox,
            'is_active' => true,
        ]);
    }
}
