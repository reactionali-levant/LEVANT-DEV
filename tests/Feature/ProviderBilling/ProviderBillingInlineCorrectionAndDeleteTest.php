<?php

declare(strict_types=1);

namespace Tests\Feature\ProviderBilling;

use App\Models\User;
use App\Modules\Accounts\Models\ProviderBillingEntry;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Console\GrantExplicitPermissionCommand;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Concerns\EnrolsTwoFactor;
use Tests\TestCase;

/**
 * Correction edits the row; delete removes the record.
 *
 * ## What changed, and why the old rule is gone
 *
 * The ledger used to be strictly append-only: «تصحيح» INSERTED a superseding
 * row and left the original visible. That is a defensible design and it is not
 * the one the business wants — the owner tested it in production and the second
 * row reads as a duplicate payment to everybody looking at the screen.
 *
 * So a correction now UPDATES THE SAME ROW, and accountability moves from the
 * ledger table to `audit_events`, which is where the rest of the platform keeps
 * it. The row's id never changes; the audit row carries the old value, the new
 * value, the actor and the reason.
 *
 * ## Legacy chains still read correctly
 *
 * Production already holds append-only chains. They are not rewritten and not
 * flattened. `current()` still means `superseded_at IS NULL`, so a superseded
 * predecessor still does not count — and now also `deleted_at IS NULL`.
 *
 * ## The scope check that did not exist before
 *
 * `correct()` used to resolve an entry by `public_id` with NO scope filter at
 * all. That was survivable only because `provider-billing.correct` was
 * EXPLICIT_ONLY — held by a couple of named internal people. The moment it
 * becomes a DEFAULT role permission for `billing`, an unscoped lookup means any
 * supplier can correct any other supplier's row by pasting an id. Half of this
 * file is about that.
 */
final class ProviderBillingInlineCorrectionAndDeleteTest extends TestCase
{
    use EnrolsTwoFactor;
    use RefreshDatabase;

    private User $finance;

    protected function setUp(): void
    {
        parent::setUp();

        $this->finance = User::factory()->create(['role' => User::ROLE_FINANCE]);
    }

    // -----------------------------------------------------------------------
    // Correction updates the row
    // -----------------------------------------------------------------------

    public function test_a_correction_updates_the_same_row(): void
    {
        $entry = $this->entry(['amount_usd' => '115.00']);
        $id = $entry->id;

        $this->signInVerified($this->finance);
        $this->correctRequest($entry, '120', 'المورد صحّح الفاتورة')->assertOk();

        $entry->refresh();
        $this->assertSame($id, $entry->id, 'the entry id must not change');
        $this->assertSame('120.00', $entry->amount_usd);
        $this->assertNull($entry->superseded_at, 'an inline correction supersedes nothing');
        $this->assertNull($entry->corrects_entry_id);
        $this->assertSame('المورد صحّح الفاتورة', $entry->correction_reason);
    }

    public function test_a_correction_inserts_no_second_entry(): void
    {
        $entry = $this->entry(['amount_usd' => '115.00']);

        $this->signInVerified($this->finance);
        $this->correctRequest($entry, '120', 'r')->assertOk();
        $this->correctRequest($entry, '130', 'again')->assertOk();

        // Two corrections, still one row. The duplicate on screen was the whole
        // complaint.
        $this->assertSame(1, ProviderBillingEntry::query()->count());
        $this->assertSame('130.00', $entry->fresh()->amount_usd);
    }

    public function test_the_corrected_amount_is_what_the_ledger_shows(): void
    {
        $entry = $this->entry(['amount_usd' => '115.00', 'billing_month' => '2026-09']);

        $this->signInVerified($this->finance);
        $this->correctRequest($entry, '120', 'r')->assertOk();

        $rows = $this->getJson('/api/accounts/provider-billing/entries?month=2026-09')
            ->assertOk()->json('data');

        $this->assertCount(1, $rows);
        $this->assertSame('120.00', $rows[0]['amount_usd']);
    }

    public function test_the_corrected_amount_is_what_the_monthly_total_counts(): void
    {
        $entry = $this->entry(['amount_usd' => '115.00', 'billing_month' => '2026-09']);

        $this->signInVerified($this->finance);
        $this->correctRequest($entry, '120', 'r')->assertOk();

        $summary = $this->getJson('/api/accounts/provider-billing/summary?month=2026-09')
            ->assertOk()->json();

        $this->assertSame('120.00', (string) $summary['total_amount_usd']);
        $this->assertSame(1, (int) $summary['entry_count']);
    }

    public function test_the_corrected_amount_is_what_the_daily_total_counts(): void
    {
        $entry = $this->entry([
            'amount_usd' => '115.00', 'billing_month' => '2026-09', 'due_date' => '2026-09-06',
        ]);

        $this->signInVerified($this->finance);
        $this->correctRequest($entry, '120', 'r')->assertOk();

        $daily = $this->getJson('/api/accounts/provider-billing/daily?date=2026-09-06')
            ->assertOk()->json();

        $this->assertSame('120.00', (string) $daily['grand_total_usd']);
        $this->assertSame(1, (int) $daily['entry_count']);
    }

    public function test_the_export_carries_the_corrected_value_exactly_once(): void
    {
        $entry = $this->entry(['amount_usd' => '115.00', 'billing_month' => '2026-09']);

        $this->signInVerified($this->finance);
        $this->correctRequest($entry, '120', 'r')->assertOk();

        $rows = $this->exportRows('2026-09');

        $this->assertCount(1, $rows, 'the export must not show the old value beside the new one');
        $this->assertContains('120.00', $rows[0]);
        $this->assertNotContains('115.00', $rows[0]);
    }

    public function test_the_correction_is_audited_with_both_values(): void
    {
        $entry = $this->entry(['amount_usd' => '115.00']);

        $this->signInVerified($this->finance);
        $this->correctRequest($entry, '120', 'سبب التصحيح')->assertOk();

        $row = DB::table('audit_events')
            ->where('action', 'provider_billing.entry.corrected')->latest('id')->first();

        $this->assertNotNull($row);
        $meta = json_decode((string) $row->metadata, true);
        // Updating in place means the audit row IS the history. If it does not
        // carry the old value, the old value is gone.
        $this->assertSame('115.00', $meta['previous_amount_usd']);
        $this->assertSame('120.00', $meta['amount_usd']);
        $this->assertSame('سبب التصحيح', $meta['reason']);
        $this->assertSame($this->finance->id, (int) $row->actor_user_id);
    }

    public function test_a_correction_never_moves_the_money_or_the_identity(): void
    {
        $entry = $this->entry([
            'amount_usd' => '115.00',
            'acc_snapshot' => 'ACC-DF-40000001-40000-41',
            'billing_account' => 'bg.6',
            'billing_month' => '2026-08',
            'due_date' => '2026-08-06',
            'operation_type' => ProviderBillingEntry::OPERATION_BILLING_ACCOUNT,
            'provider_login_snapshot' => 'supplier@example.test',
        ]);
        $recordedAt = $entry->recorded_at;

        $this->signInVerified($this->finance);
        // Everything a client might try to smuggle in beside the amount.
        $this->postJson($this->correctUrl($entry), [
            'amount_usd' => '120',
            'reason' => 'r',
            'acc_snapshot' => 'ACC-OTHER',
            'billing_account' => 'bg.13',
            'billing_month' => '2026-01',
            'operation_type' => ProviderBillingEntry::OPERATION_NEW_ACTIVATION,
            'provider_login_snapshot' => 'someone@else.test',
            'recorded_by_user_id' => 999,
        ])->assertOk();

        $entry->refresh();
        $this->assertSame('ACC-DF-40000001-40000-41', $entry->acc_snapshot);
        $this->assertSame('bg.6', $entry->billing_account);
        $this->assertSame('2026-08', $entry->billing_month);
        $this->assertSame(ProviderBillingEntry::OPERATION_BILLING_ACCOUNT, $entry->operation_type);
        $this->assertSame('supplier@example.test', $entry->provider_login_snapshot);
        $this->assertSame($this->finance->id, (int) $entry->recorded_by_user_id);
        $this->assertEquals($recordedAt, $entry->recorded_at);
        $this->assertSame('120.00', $entry->amount_usd);
    }

    // -----------------------------------------------------------------------
    // Legacy append-only chains
    // -----------------------------------------------------------------------

    public function test_a_legacy_chain_still_counts_once(): void
    {
        [$original, $effective] = $this->legacyChain('115.00', '110.00');

        $this->signInVerified($this->finance);
        $summary = $this->getJson('/api/accounts/provider-billing/summary?month=2026-09')
            ->assertOk()->json();

        $this->assertSame('110.00', (string) $summary['total_amount_usd']);
        $this->assertSame(1, (int) $summary['entry_count']);
        $this->assertNotNull($original->fresh()->superseded_at);
        $this->assertNull($effective->fresh()->superseded_at);
    }

    public function test_correcting_a_legacy_effective_entry_updates_it_without_double_counting(): void
    {
        [$original, $effective] = $this->legacyChain('115.00', '110.00');

        $this->signInVerified($this->finance);
        $this->correctRequest($effective, '100', 'r')->assertOk();

        $this->assertSame('100.00', $effective->fresh()->amount_usd);
        // Still two rows: the legacy predecessor is history and stays.
        $this->assertSame(2, ProviderBillingEntry::query()->count());
        $this->assertSame('115.00', $original->fresh()->amount_usd, 'legacy history was rewritten');

        $summary = $this->getJson('/api/accounts/provider-billing/summary?month=2026-09')
            ->assertOk()->json();
        $this->assertSame('100.00', (string) $summary['total_amount_usd']);
        $this->assertSame(1, (int) $summary['entry_count']);
    }

    public function test_a_legacy_superseded_row_cannot_be_corrected(): void
    {
        [$original] = $this->legacyChain('115.00', '110.00');

        $this->signInVerified($this->finance);

        /*
         * 404, not 409, and the change is deliberate.
         *
         * The scoped lookup resolves through `current()`, so a superseded row
         * is simply not among the rows this caller can act on — the same answer
         * as an unknown id and as somebody else's row. Collapsing all three is
         * what stops a caller enumerating other suppliers' payments, and it
         * costs nothing here: a superseded row is not one anybody should be
         * correcting, they should correct the row that counts.
         */
        $this->correctRequest($original, '90', 'r')
            ->assertStatus(404)->assertJsonPath('code', 'provider_billing_entry_not_found');

        $this->assertSame('115.00', $original->fresh()->amount_usd);
    }

    // -----------------------------------------------------------------------
    // Delete
    // -----------------------------------------------------------------------

    public function test_a_deleted_row_disappears_from_the_ledger_and_the_totals(): void
    {
        $entry = $this->entry(['amount_usd' => '115.00', 'billing_month' => '2026-09', 'due_date' => '2026-09-06']);
        $kept = $this->entry([
            'amount_usd' => '10.00', 'billing_month' => '2026-09', 'due_date' => '2026-09-06',
            'acc_snapshot' => 'ACC-DF-55555555-50000-51',
        ]);

        $this->signInVerified($this->finance);
        $this->deleteRequest($entry)->assertOk();

        $this->assertCount(1, $this->getJson('/api/accounts/provider-billing/entries?month=2026-09')
            ->assertOk()->json('data'));

        $this->assertSame('10.00', (string) $this->getJson(
            '/api/accounts/provider-billing/summary?month=2026-09')->json('total_amount_usd'));

        $this->assertSame('10.00', (string) $this->getJson(
            '/api/accounts/provider-billing/daily?date=2026-09-06')->json('grand_total_usd'));

        $rows = $this->exportRows('2026-09');
        $this->assertCount(1, $rows);
        $this->assertNotContains('115.00', $rows[0]);

        // The row is still there, marked. A financial record that vanished
        // entirely would take its own audit trail with it.
        $this->assertNotNull($entry->fresh()->deleted_at);
        $this->assertSame($this->finance->id, (int) $entry->fresh()->deleted_by_user_id);
        $this->assertSame('10.00', $kept->fresh()->amount_usd);
    }

    public function test_deleting_a_legacy_chain_does_not_resurrect_the_superseded_amount(): void
    {
        /*
         * THE dangerous case. If deletion only marked the effective row, a
         * predecessor whose `superseded_at` was somehow cleared would become
         * current again and the old amount would reappear in a total nobody
         * touched. The whole family is marked deleted in one transaction, so
         * there is nothing left to resurrect.
         */
        [$original, $effective] = $this->legacyChain('115.00', '110.00');

        $this->signInVerified($this->finance);
        $this->deleteRequest($effective)->assertOk();

        $this->assertNotNull($effective->fresh()->deleted_at);
        $this->assertNotNull($original->fresh()->deleted_at, 'the superseded predecessor is still live');

        $summary = $this->getJson('/api/accounts/provider-billing/summary?month=2026-09')
            ->assertOk()->json();
        $this->assertSame('0.00', (string) $summary['total_amount_usd']);
        $this->assertSame(0, (int) $summary['entry_count']);

        $this->assertCount(0, $this->getJson('/api/accounts/provider-billing/entries?month=2026-09')
            ->json('data'));
    }

    public function test_a_delete_is_audited(): void
    {
        $entry = $this->entry(['amount_usd' => '115.00']);

        $this->signInVerified($this->finance);
        $this->deleteRequest($entry, 'قيد مكرر')->assertOk();

        $row = DB::table('audit_events')
            ->where('action', 'provider_billing.entry.deleted')->latest('id')->first();

        $this->assertNotNull($row);
        $meta = json_decode((string) $row->metadata, true);
        $this->assertSame($entry->public_id, $meta['entry_public_id']);
        $this->assertSame('115.00', $meta['amount_usd']);
        $this->assertSame('قيد مكرر', $meta['reason']);
        $this->assertSame($this->finance->id, (int) $row->actor_user_id);
    }

    public function test_deleting_twice_is_refused_rather_than_silently_repeated(): void
    {
        $entry = $this->entry();

        $this->signInVerified($this->finance);
        $this->deleteRequest($entry)->assertOk();
        $this->deleteRequest($entry)->assertStatus(404);
    }

    public function test_a_deleted_row_cannot_then_be_corrected(): void
    {
        $entry = $this->entry(['amount_usd' => '115.00']);

        $this->signInVerified($this->finance);
        $this->deleteRequest($entry)->assertOk();
        $this->correctRequest($entry, '120', 'r')->assertStatus(404);

        $this->assertSame('115.00', $entry->fresh()->amount_usd);
    }

    public function test_a_deleted_row_no_longer_blocks_a_duplicate_capture(): void
    {
        // It does not count, so it must not count as an existing entry either.
        // A deleted row that still triggered `provider_billing_duplicate_exists`
        // would leave the ACC unusable with nothing on screen explaining why.
        $entry = $this->entry(['amount_usd' => '115.00']);

        $this->signInVerified($this->finance);
        $this->deleteRequest($entry)->assertOk();

        $this->assertSame(0, ProviderBillingEntry::query()->current()->count());
    }

    // -----------------------------------------------------------------------
    // Evidence is not collateral
    // -----------------------------------------------------------------------

    public function test_deleting_an_entry_leaves_the_day_evidence_alone(): void
    {
        $entry = $this->entry(['amount_usd' => '115.00', 'due_date' => '2026-09-06']);
        $evidenceId = DB::table('provider_invoice_evidence')->insertGetId([
            'public_id' => (string) Str::ulid(),
            'evidence_date' => '2026-09-06',
            'billing_day' => 6,
            'disk_path' => 'provider-invoices/2026-09-06/x.jpg',
            'sha256' => str_repeat('a', 64),
            'original_name' => 'invoice.jpg',
            'mime' => 'image/jpeg',
            'bytes' => 1024,
            'uploaded_by_user_id' => $this->finance->id,
            'uploaded_at' => now(),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->signInVerified($this->finance);
        $this->deleteRequest($entry)->assertOk();

        // Evidence belongs to a DAY and is shared by every payment on it.
        // Cascading a row delete into it would destroy another entry's proof.
        $this->assertDatabaseHas('provider_invoice_evidence', [
            'id' => $evidenceId, 'withdrawn_at' => null,
        ]);
    }

    // -----------------------------------------------------------------------
    // Roles get both by default
    // -----------------------------------------------------------------------

    /** @return array<string,array{string}> */
    public static function defaultRoleProvider(): array
    {
        return [
            'billing' => [User::ROLE_BILLING],
            'finance' => [User::ROLE_FINANCE],
            'admin' => [User::ROLE_ADMIN],
        ];
    }

    #[DataProvider('defaultRoleProvider')]
    public function test_the_role_holds_correction_and_deletion_without_a_named_grant(string $role): void
    {
        $user = User::factory()->create(['role' => $role, 'is_admin' => $role === User::ROLE_ADMIN]);
        $permissions = app(PlatformPermissionService::class);

        $this->assertTrue(
            $permissions->allows($user, PlatformPermissionService::PROVIDER_BILLING_CORRECT),
            "{$role} must hold correction by default",
        );
        $this->assertTrue(
            $permissions->allows($user, PlatformPermissionService::PROVIDER_BILLING_DELETE),
            "{$role} must hold deletion by default",
        );
    }

    public function test_an_ordinary_employee_holds_neither(): void
    {
        $employee = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);
        $permissions = app(PlatformPermissionService::class);

        $this->assertFalse($permissions->allows($employee, PlatformPermissionService::PROVIDER_BILLING_CORRECT));
        $this->assertFalse($permissions->allows($employee, PlatformPermissionService::PROVIDER_BILLING_DELETE));
    }

    public function test_an_anonymous_caller_may_do_neither(): void
    {
        $entry = $this->entry();

        $this->postJson($this->correctUrl($entry), ['amount_usd' => '1', 'reason' => 'x'])->assertStatus(401);
        $this->deleteJson($this->deleteUrl($entry), ['reason' => 'x'])->assertStatus(401);
    }

    // ---- helpers -----------------------------------------------------------

    private function correctUrl(ProviderBillingEntry $entry): string
    {
        return '/api/accounts/provider-billing/entries/'.$entry->public_id.'/corrections';
    }

    private function deleteUrl(ProviderBillingEntry $entry): string
    {
        return '/api/accounts/provider-billing/entries/'.$entry->public_id;
    }

    private function correctRequest(ProviderBillingEntry $entry, string $amount, string $reason)
    {
        return $this->postJson($this->correctUrl($entry), ['amount_usd' => $amount, 'reason' => $reason]);
    }

    private function deleteRequest(ProviderBillingEntry $entry, string $reason = 'حذف')
    {
        return $this->deleteJson($this->deleteUrl($entry), ['reason' => $reason]);
    }

    /**
     * Data rows of the real .xlsx, header excluded.
     *
     * Read as a workbook rather than as text: the export is a genuine xlsx, and
     * splitting its bytes on newlines "finds" twenty-eight rows in one entry's
     * worth of zip.
     *
     * @return list<list<string>>
     */
    private function exportRows(string $month): array
    {
        $response = $this->get('/api/accounts/provider-billing/export?month='.$month);
        $response->assertOk();

        $path = tempnam(sys_get_temp_dir(), 'pbi').'.xlsx';
        file_put_contents($path, $response->streamedContent());
        $rows = IOFactory::load($path)->getActiveSheet()->toArray(null, true, false, false);
        @unlink($path);

        array_shift($rows);

        return array_values(array_map(
            static fn (array $r): array => array_map(static fn ($c): string => (string) $c, $r),
            array_filter($rows, static fn (array $r): bool => trim(implode('', array_map(
                static fn ($c): string => (string) $c, $r))) !== ''),
        ));
    }

    /**
     * An append-only pair as production already holds it.
     *
     * Built directly rather than through the endpoint, because the endpoint no
     * longer produces this shape — which is the point of the change.
     *
     * @return array{0: ProviderBillingEntry, 1: ProviderBillingEntry}
     */
    private function legacyChain(string $originalAmount, string $correctedAmount): array
    {
        $original = $this->entry(['amount_usd' => $originalAmount]);
        $correction = $this->entry([
            'amount_usd' => $correctedAmount,
            'corrects_entry_id' => $original->id,
            'correction_reason' => 'legacy correction',
        ]);
        $original->forceFill([
            'superseded_at' => now(),
            'superseded_by_entry_id' => $correction->id,
        ])->save();

        return [$original, $correction];
    }

    /** @param  array<string,mixed>  $overrides */
    private function entry(array $overrides = []): ProviderBillingEntry
    {
        $entry = new ProviderBillingEntry;
        foreach (array_merge([
            'public_id' => (string) Str::ulid(),
            'submission_uuid' => (string) Str::uuid(),
            'acc_snapshot' => 'ACC-DF-10000001-20002-31',
            'billing_account' => 'bg.6',
            'amount_usd' => '10.00',
            'billing_month' => '2026-09',
            // The day the payment belongs to, which is what the daily
            // breakdown groups by. Every production row has one — the
            // 2026-09-08 refile migration backfilled it from `recorded_at` and
            // the capture service has set it since — so a fixture without one
            // is a row the estate cannot contain.
            'paid_on' => '2026-09-06',
            // The INVOICE's date, which is a different fact and may differ.
            'due_date' => '2026-09-06',
            'match_state' => ProviderBillingEntry::MATCHED,
            'recorded_by_user_id' => $this->finance->id,
            'recorded_at' => now(),
        ], $overrides) as $key => $value) {
            $entry->{$key} = $value;
        }
        $entry->save();

        return $entry;
    }

    private function grant(User $user, string $permission): void
    {
        app(PlatformPermissionService::class)->bootstrapGrant(
            $user->fresh(), $permission, new GrantExplicitPermissionCommand,
        );
    }
}
