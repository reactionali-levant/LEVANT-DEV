<?php

declare(strict_types=1);

namespace Tests\Feature\ProviderBilling;

use App\Models\User;
use App\Modules\Accounts\Models\ProviderBillingCapturer;
use App\Modules\Accounts\Models\ProviderBillingEntry;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Console\GrantExplicitPermissionCommand;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\EnrolsTwoFactor;
use Tests\TestCase;

/**
 * Whose rows a supplier may correct and delete.
 *
 * This file is the reason the permission change is safe.
 *
 * `provider-billing.correct` used to be EXPLICIT_ONLY — granted to a couple of
 * named internal people — and the endpoint resolved an entry by bare
 * `public_id` with no scope filter at all. That combination was survivable.
 * The owner has now made correction and deletion DEFAULTS for `billing`, and
 * the same unscoped lookup would mean any supplier can restate or remove any
 * other supplier's payment by pasting an id they guessed or saw once.
 *
 * So both endpoints resolve through `ProviderBillingAuthorizer::entryInScopeFor()`,
 * which runs the lookup inside the caller's own `ProviderBillingViewScope` —
 * the SAME scope the ledger page is built from. Every refusal below is a 404,
 * identical to an unknown id, because a caller who can tell "not yours" from
 * "no such row" can enumerate what other suppliers have paid.
 */
final class SupplierCorrectionDeleteScopeTest extends TestCase
{
    use EnrolsTwoFactor;
    use RefreshDatabase;

    private const MINE = 'bg.13';

    private const FOREIGN = 'bg.19';

    private const MONTH = '2026-09';

    private User $supplier;

    private User $otherSupplier;

    protected function setUp(): void
    {
        parent::setUp();

        $this->supplier = User::factory()->create(['role' => User::ROLE_BILLING]);
        $this->grant($this->supplier, PlatformPermissionService::PROVIDER_BILLING_CAPTURE);
        $this->grant($this->supplier, PlatformPermissionService::PROVIDER_BILLING_DIRECT_CAPTURE);
        $this->assign($this->supplier, self::MINE);

        $this->otherSupplier = User::factory()->create(['role' => User::ROLE_BILLING]);
        $this->grant($this->otherSupplier, PlatformPermissionService::PROVIDER_BILLING_CAPTURE);
        $this->grant($this->otherSupplier, PlatformPermissionService::PROVIDER_BILLING_DIRECT_CAPTURE);
        $this->assign($this->otherSupplier, self::FOREIGN);
    }

    // -----------------------------------------------------------------------
    // What a supplier MAY do
    // -----------------------------------------------------------------------

    public function test_a_supplier_can_correct_an_entry_on_their_assigned_mailbox(): void
    {
        $entry = $this->entry(self::MINE, $this->supplier, '100');

        $this->signInVerified($this->supplier);
        $this->correct($entry, '120')->assertOk();

        $this->assertSame('120.00', $entry->fresh()->amount_usd);
        $this->assertSame(1, ProviderBillingEntry::query()->count());
    }

    public function test_a_supplier_can_correct_their_own_direct_entry(): void
    {
        $entry = $this->directEntry($this->supplier, '100');

        $this->signInVerified($this->supplier);
        $this->correct($entry, '90')->assertOk();

        $this->assertSame('90.00', $entry->fresh()->amount_usd);
    }

    public function test_a_supplier_can_delete_an_entry_on_their_assigned_mailbox(): void
    {
        $entry = $this->entry(self::MINE, $this->supplier, '100');

        $this->signInVerified($this->supplier);
        $this->removeEntry($entry)->assertOk();

        $this->assertNotNull($entry->fresh()->deleted_at);
        $this->assertSame($this->supplier->id, (int) $entry->fresh()->deleted_by_user_id);
    }

    public function test_a_supplier_can_delete_their_own_direct_entry(): void
    {
        $entry = $this->directEntry($this->supplier, '100');

        $this->signInVerified($this->supplier);
        $this->removeEntry($entry)->assertOk();

        $this->assertNotNull($entry->fresh()->deleted_at);
    }

    // -----------------------------------------------------------------------
    // What a supplier MAY NOT do
    // -----------------------------------------------------------------------

    public function test_a_supplier_cannot_correct_another_suppliers_direct_entry(): void
    {
        $foreign = $this->directEntry($this->otherSupplier, '100');

        $this->signInVerified($this->supplier);
        $this->correct($foreign, '1')
            ->assertStatus(404)
            ->assertJsonPath('code', 'provider_billing_entry_not_found');

        $this->assertSame('100.00', $foreign->fresh()->amount_usd);
    }

    public function test_a_supplier_cannot_delete_another_suppliers_direct_entry(): void
    {
        $foreign = $this->directEntry($this->otherSupplier, '100');

        $this->signInVerified($this->supplier);
        $this->removeEntry($foreign)->assertStatus(404);

        $this->assertNull($foreign->fresh()->deleted_at);
    }

    public function test_a_supplier_cannot_correct_an_unassigned_mailbox_entry(): void
    {
        $foreign = $this->entry(self::FOREIGN, $this->otherSupplier, '100');

        $this->signInVerified($this->supplier);
        $this->correct($foreign, '1')->assertStatus(404);

        $this->assertSame('100.00', $foreign->fresh()->amount_usd);
    }

    public function test_a_supplier_cannot_delete_an_unassigned_mailbox_entry(): void
    {
        $foreign = $this->entry(self::FOREIGN, $this->otherSupplier, '100');

        $this->signInVerified($this->supplier);
        $this->removeEntry($foreign)->assertStatus(404);

        $this->assertNull($foreign->fresh()->deleted_at);
    }

    public function test_a_revoked_assignment_ends_the_ability_to_correct(): void
    {
        // The mailbox list is the boundary, read live. An entry that WAS theirs
        // stops being theirs the moment the assignment is deactivated.
        $entry = $this->entry(self::MINE, $this->supplier, '100');
        ProviderBillingCapturer::query()
            ->where('user_id', $this->supplier->id)
            ->update(['is_active' => false]);

        $this->signInVerified($this->supplier->fresh());
        $this->correct($entry, '1')->assertStatus(404);
        $this->removeEntry($entry)->assertStatus(404);

        $this->assertSame('100.00', $entry->fresh()->amount_usd);
    }

    public function test_a_mailbox_entry_the_supplier_merely_recorded_is_not_reachable_once_reassigned(): void
    {
        /*
         * `recorded_by_user_id` is not the boundary for a MAILBOX entry — the
         * assignment is. A supplier who captured a row for `bg.19` before it
         * moved to somebody else must not keep write access to it through
         * having typed it.
         */
        $entry = $this->entry(self::FOREIGN, $this->supplier, '100');

        $this->signInVerified($this->supplier);
        $this->correct($entry, '1')->assertStatus(404);
        $this->removeEntry($entry)->assertStatus(404);
    }

    // -----------------------------------------------------------------------
    // Finance and Admin keep the global view
    // -----------------------------------------------------------------------

    public function test_finance_can_correct_and_delete_any_entry(): void
    {
        $finance = User::factory()->create(['role' => User::ROLE_FINANCE]);
        $a = $this->entry(self::FOREIGN, $this->otherSupplier, '100');
        $b = $this->entry(self::MINE, $this->supplier, '100');

        $this->signInVerified($finance);
        $this->correct($a, '111')->assertOk();
        $this->removeEntry($b)->assertOk();

        $this->assertSame('111.00', $a->fresh()->amount_usd);
        $this->assertNotNull($b->fresh()->deleted_at);
    }

    public function test_admin_can_correct_and_delete_any_entry(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_admin' => true]);

        /*
         * The ledger view is granted BY NAME now. `admin` stopped receiving it
         * as a role default, because reconciling the estate's supplier cost is a
         * job somebody is given rather than something every administrator gets
         * on the day their account is created. Without it this actor has no view
         * SCOPE, and `.correct` / `.delete` resolve no rows at all — which is
         * the production shape, so the fixtures say it out loud.
         */
        app(PlatformPermissionService::class)->bootstrapGrant(
            $admin,
            PlatformPermissionService::PROVIDER_BILLING_VIEW,
            new GrantExplicitPermissionCommand,
        );
        $admin = $admin->fresh();
        $a = $this->entry(self::FOREIGN, $this->otherSupplier, '100');
        $b = $this->directEntry($this->otherSupplier, '100');

        $this->signInVerified($admin);
        $this->correct($a, '111')->assertOk();
        $this->removeEntry($b)->assertOk();

        $this->assertSame('111.00', $a->fresh()->amount_usd);
        $this->assertNotNull($b->fresh()->deleted_at);
    }

    // -----------------------------------------------------------------------
    // Nothing else about the supplier widened
    // -----------------------------------------------------------------------

    public function test_the_supplier_still_holds_no_global_ledger_view(): void
    {
        $permissions = app(PlatformPermissionService::class);

        // The whole point of the scope work: correction and deletion arrived
        // WITHOUT `provider-billing.view`, which is what Finance's global
        // workspace rests on.
        $this->assertFalse($permissions->allows($this->supplier, PlatformPermissionService::PROVIDER_BILLING_VIEW));
        $this->assertFalse($permissions->allows($this->supplier, PlatformPermissionService::PROVIDER_BILLING_EVIDENCE_MANAGE));
        $this->assertTrue($permissions->allows($this->supplier, PlatformPermissionService::PROVIDER_BILLING_CORRECT));
        $this->assertTrue($permissions->allows($this->supplier, PlatformPermissionService::PROVIDER_BILLING_DELETE));
    }

    public function test_the_supplier_sees_only_their_own_rows_in_the_ledger(): void
    {
        $this->entry(self::MINE, $this->supplier, '100');
        $this->entry(self::FOREIGN, $this->otherSupplier, '200');

        $this->signInVerified($this->supplier);
        $rows = $this->getJson('/api/accounts/provider-billing/entries?month='.self::MONTH)
            ->assertOk()->json('data');

        $this->assertCount(1, $rows);
        $this->assertSame('100.00', $rows[0]['amount_usd']);
    }

    public function test_direct_capture_permission_still_governs_direct_work(): void
    {
        // Unchanged by this feature: correction and deletion are not a route to
        // direct capture, and removing direct capture does not remove them.
        $plain = User::factory()->create(['role' => User::ROLE_BILLING]);
        $this->grant($plain, PlatformPermissionService::PROVIDER_BILLING_CAPTURE);
        $this->assign($plain, self::MINE);

        $permissions = app(PlatformPermissionService::class);
        $this->assertFalse($permissions->allows($plain, PlatformPermissionService::PROVIDER_BILLING_DIRECT_CAPTURE));
        $this->assertTrue($permissions->allows($plain, PlatformPermissionService::PROVIDER_BILLING_CORRECT));
    }

    public function test_a_supplier_with_nothing_assigned_reaches_nothing(): void
    {
        $bare = User::factory()->create(['role' => User::ROLE_BILLING]);
        $this->grant($bare, PlatformPermissionService::PROVIDER_BILLING_CAPTURE);
        $entry = $this->entry(self::MINE, $this->supplier, '100');

        $this->signInVerified($bare);
        $this->correct($entry, '1')->assertStatus(404);
        $this->removeEntry($entry)->assertStatus(404);
    }

    // ---- helpers -----------------------------------------------------------

    private function correct(ProviderBillingEntry $entry, string $amount)
    {
        return $this->postJson(
            '/api/accounts/provider-billing/entries/'.$entry->public_id.'/corrections',
            ['amount_usd' => $amount, 'reason' => 'تصحيح'],
        );
    }

    private function removeEntry(ProviderBillingEntry $entry)
    {
        return $this->deleteJson(
            '/api/accounts/provider-billing/entries/'.$entry->public_id,
            ['reason' => 'حذف'],
        );
    }

    private function entry(string $mailbox, User $recordedBy, string $amount): ProviderBillingEntry
    {
        return $this->row([
            'billing_account' => $mailbox,
            'recorded_by_user_id' => $recordedBy->id,
            'amount_usd' => $amount.'.00',
            'operation_type' => ProviderBillingEntry::OPERATION_BILLING_ACCOUNT,
        ]);
    }

    private function directEntry(User $recordedBy, string $amount): ProviderBillingEntry
    {
        return $this->row([
            // A direct entry has NO mailbox — that is what makes ownership the
            // recorded actor rather than an assignment.
            'billing_account' => null,
            'recorded_by_user_id' => $recordedBy->id,
            'amount_usd' => $amount.'.00',
            'operation_type' => ProviderBillingEntry::OPERATION_NEW_ACTIVATION,
            'provider_login_snapshot' => 'independent@example.test',
        ]);
    }

    /** @param  array<string,mixed>  $attributes */
    private function row(array $attributes): ProviderBillingEntry
    {
        $entry = new ProviderBillingEntry;
        foreach (array_merge([
            'public_id' => (string) Str::ulid(),
            'submission_uuid' => (string) Str::uuid(),
            'acc_snapshot' => 'ACC-DF-'.random_int(10000000, 99999999).'-20002-31',
            'billing_month' => self::MONTH,
            'due_date' => '2026-09-13',
            'paid_on' => '2026-09-13',
            'match_state' => ProviderBillingEntry::UNMATCHED,
            'recorded_at' => now(),
        ], $attributes) as $key => $value) {
            $entry->{$key} = $value;
        }
        $entry->save();

        return $entry;
    }

    private function assign(User $user, string $mailbox): void
    {
        ProviderBillingCapturer::query()->create([
            'user_id' => $user->id,
            'billing_account' => $mailbox,
            'is_active' => true,
        ]);
    }

    private function grant(User $user, string $permission): void
    {
        app(PlatformPermissionService::class)->bootstrapGrant(
            $user->fresh(), $permission, new GrantExplicitPermissionCommand,
        );
    }
}
