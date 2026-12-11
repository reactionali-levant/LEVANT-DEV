<?php

declare(strict_types=1);

namespace Tests\Feature\ProviderBilling;

use App\Models\User;
use App\Modules\Accounts\Models\ProviderBillingEntry;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\ProviderBilling\ProviderBillingAccountNumberResolver;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Console\GrantExplicitPermissionCommand;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use Tests\Feature\Concerns\EnrolsTwoFactor;
use Tests\TestCase;

/**
 * الرقم — the real business number behind a captured ACC.
 *
 * The ledger could say whether a payment matched an account but never WHICH
 * account, so reconciling it against an invoice meant looking every ACC up by
 * hand. This resolves the number the estate actually uses, from the two places
 * it legitimately exists.
 *
 * The rule that carries the risk is the second one. A direct capture happens
 * before Data Entry creates the account, so those rows have no match and the
 * number is read out of the Starlink login instead — which is inference, and is
 * fenced accordingly. The fence that matters most is the operation type: a
 * BILLING mailbox holds many accounts and its login names none of them, so
 * `bg.13` must never be rendered as a device number.
 */
final class ProviderBillingAccountNumberTest extends TestCase
{
    use EnrolsTwoFactor;
    use RefreshDatabase;

    private User $finance;

    private ProviderBillingAccountNumberResolver $resolver;

    protected function setUp(): void
    {
        parent::setUp();

        $this->finance = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);
        app(PlatformPermissionService::class)->bootstrapGrant(
            $this->finance,
            PlatformPermissionService::PROVIDER_BILLING_VIEW,
            new GrantExplicitPermissionCommand,
        );
        $this->resolver = app(ProviderBillingAccountNumberResolver::class);
    }

    // ---- source 1: the LEVANT record ---------------------------------------

    public function test_a_matched_acc_resolves_to_the_canonical_levent_number(): void
    {
        $account = $this->account('453', 'ACC-DF-10000001-20002-31');
        $entry = $this->entry([
            'starlink_account_id' => $account->id,
            'acc_snapshot' => 'ACC-DF-10000001-20002-31',
        ]);

        $resolved = $this->resolve($entry);

        $this->assertSame('453', $resolved->number);
        $this->assertSame(ProviderBillingAccountNumberResolver::SOURCE_LEVENT, $resolved->source);
    }

    /**
     * The existing record always wins.
     *
     * A login could be provisioned under one number and the device later
     * recorded under another; the LEVANT row is what every other screen, export
     * and report in the platform is filed under, so a derived value must never
     * be able to contradict it.
     */
    public function test_the_levent_record_wins_over_a_login_that_would_derive_another_number(): void
    {
        $account = $this->account('453', 'ACC-DF-10000001-20002-31');
        $entry = $this->entry([
            'starlink_account_id' => $account->id,
            'acc_snapshot' => 'ACC-DF-10000001-20002-31',
            'operation_type' => ProviderBillingEntry::OPERATION_NEW_ACTIVATION,
            // Would derive M204 on its own.
            'provider_login_snapshot' => 'ahmadsham204@shamstar.site',
        ]);

        $resolved = $this->resolve($entry);

        $this->assertSame('453', $resolved->number);
        $this->assertSame(ProviderBillingAccountNumberResolver::SOURCE_LEVENT, $resolved->source);
    }

    /**
     * An account Data Entry created AFTER the capture resolves on the next read.
     *
     * This is why the ACC is matched live rather than only through the link the
     * capture stored: that link is null forever on a row captured early, and the
     * owner asked for no reconciliation job. The account appearing is the
     * reconciliation.
     */
    public function test_an_account_created_later_resolves_without_any_backfill(): void
    {
        $entry = $this->entry([
            'starlink_account_id' => null,
            'acc_snapshot' => 'ACC-DF-77000001-70007-71',
            'operation_type' => ProviderBillingEntry::OPERATION_NEW_ACTIVATION,
            'provider_login_snapshot' => 'ahmadsham204@shamstar.site',
            'match_state' => ProviderBillingEntry::UNMATCHED,
        ]);

        $this->assertSame('M204', $this->resolve($entry)->number, 'derived while unknown');

        // Data Entry creates the row.
        $this->account('M1407', 'ACC-DF-77000001-70007-71');

        $resolved = $this->resolve($entry->fresh());

        $this->assertSame('M1407', $resolved->number, 'the record now answers instead');
        $this->assertSame(ProviderBillingAccountNumberResolver::SOURCE_LEVENT, $resolved->source);
    }

    /**
     * Two rows carrying one ACC is a data-integrity fact, not a coin toss.
     *
     * `starlink_accounts.acc_number` has been UNIQUE since the 2026-08-24
     * secondary-identifier migration, so the database will not produce this
     * state today — the index has to be dropped to reach it, which is what this
     * test does and why it says so.
     *
     * The branch stays anyway. A unique index is a deployment fact, not a
     * language guarantee: it is dropped during migrations, absent on a restored
     * or partially-migrated estate, and MySQL permits duplicate NULLs. Picking
     * whichever row the database happened to return first would put another
     * account's number beside a payment, and this column exists to be compared
     * against invoices.
     */
    public function test_an_ambiguous_acc_resolves_to_nothing_rather_than_the_first_row(): void
    {
        $this->account('111', 'ACC-DF-88000001-80008-81');
        Schema::table('starlink_accounts', function ($table): void {
            $table->dropUnique('starlink_accounts_acc_number_unique');
        });
        $this->account('222', 'ACC-DF-88000001-80008-81');

        $entry = $this->entry([
            'starlink_account_id' => null,
            'acc_snapshot' => 'ACC-DF-88000001-80008-81',
            'operation_type' => ProviderBillingEntry::OPERATION_NEW_ACTIVATION,
            'provider_login_snapshot' => null,
            'match_state' => ProviderBillingEntry::UNMATCHED,
        ]);

        $resolved = $this->resolve($entry);

        $this->assertNull($resolved->number);
        $this->assertSame(ProviderBillingAccountNumberResolver::SOURCE_NOT_FOUND, $resolved->source);
    }

    /**
     * A transfer moves the ACC; the payment keeps naming the device it paid for.
     *
     * Starlink issues a NEW `accountReferenceId` for a dish when it is
     * transferred, and that ACC can then legitimately belong to a different
     * LEVANT account. Matching September's payment by ACC alone would resolve to
     * whoever holds it now — a confident, wrong number on a reconciled month.
     *
     * This is the whole reason the stored link is consulted before the live
     * match, rather than the live match alone.
     */
    public function test_a_transferred_acc_still_resolves_to_the_account_that_was_paid_for(): void
    {
        $paid = $this->account('453', 'ACC-DF-10000001-20002-31');
        $entry = $this->entry([
            'starlink_account_id' => $paid->id,
            'acc_snapshot' => 'ACC-DF-10000001-20002-31',
        ]);

        // Starlink transfers the dish: the ACC leaves this account...
        $paid->forceFill(['acc_number' => 'ACC-DF-99999999-99999-99'])->save();
        // ...and another account picks it up.
        $this->account('777', 'ACC-DF-10000001-20002-31');

        $resolved = $this->resolve($entry->fresh());

        $this->assertSame('453', $resolved->number, 'not 777 — the payment was for this device');
        $this->assertSame(ProviderBillingAccountNumberResolver::SOURCE_LEVENT, $resolved->source);
    }

    // ---- source 2: the provider login, for DIRECT operations only -----------

    public function test_a_direct_new_activation_derives_the_mini_number_from_the_login(): void
    {
        $entry = $this->entry([
            'starlink_account_id' => null,
            'acc_snapshot' => 'ACC-XYZ-NOT-IN-LEVANT',
            'operation_type' => ProviderBillingEntry::OPERATION_NEW_ACTIVATION,
            'provider_login_snapshot' => 'ahmadsham204@shamstar.site',
            'billing_account' => null,
            'match_state' => ProviderBillingEntry::UNMATCHED,
        ]);

        $resolved = $this->resolve($entry);

        $this->assertSame('M204', $resolved->number);
        $this->assertSame(ProviderBillingAccountNumberResolver::SOURCE_LOGIN, $resolved->source);
    }

    public function test_a_direct_transfer_or_renewal_derives_the_standard_number(): void
    {
        $entry = $this->entry([
            'starlink_account_id' => null,
            'acc_snapshot' => 'ACC-XYZ-ALSO-NOT-IN-LEVANT',
            'operation_type' => ProviderBillingEntry::OPERATION_TRANSFER_OR_RENEWAL,
            'provider_login_snapshot' => 'ahmadsyria453@shamstar.site',
            'billing_account' => null,
            'match_state' => ProviderBillingEntry::UNMATCHED,
        ]);

        $resolved = $this->resolve($entry);

        $this->assertSame('453', $resolved->number, 'the standard fleet never gains an M');
        $this->assertSame(ProviderBillingAccountNumberResolver::SOURCE_LOGIN, $resolved->source);
    }

    // ---- the billing-account guard -----------------------------------------

    /**
     * The guard the whole feature is fenced by.
     *
     * A billing mailbox holds many accounts, so its login is not the number of
     * any one of them. Rendering `bg.13` in a column headed الرقم would put a
     * mailbox where a device belongs, on a screen used to check invoices.
     *
     * Two layers, independently: the operation type refuses the derivation, and
     * the parser refuses the address. This asserts the first, with an address
     * the parser WOULD accept — otherwise the parser alone would carry the test
     * and the guard could be deleted without anything failing.
     */
    public function test_a_billing_account_entry_never_derives_from_its_login(): void
    {
        $entry = $this->entry([
            'starlink_account_id' => null,
            'acc_snapshot' => 'ACC-DF-66000001-60006-61',
            'operation_type' => ProviderBillingEntry::OPERATION_BILLING_ACCOUNT,
            'billing_account' => 'bg.13',
            // Deliberately derivable. The guard, not the parser, must refuse it.
            'provider_login_snapshot' => 'ahmadsyria453@shamstar.site',
            'match_state' => ProviderBillingEntry::UNMATCHED,
        ]);

        $resolved = $this->resolve($entry);

        $this->assertNull($resolved->number);
        $this->assertSame(ProviderBillingAccountNumberResolver::SOURCE_NOT_FOUND, $resolved->source);
    }

    public function test_a_billing_account_entry_that_matches_still_resolves_normally(): void
    {
        // The control for the test above: the guard blocks DERIVATION, not the
        // row. A mailbox payment whose ACC is known shows its number like any
        // other — without this, a blanket refusal would read as the guard
        // working.
        $account = $this->account('M1407', 'ACC-DF-55000001-50005-51');
        $entry = $this->entry([
            'starlink_account_id' => $account->id,
            'acc_snapshot' => 'ACC-DF-55000001-50005-51',
            'operation_type' => ProviderBillingEntry::OPERATION_BILLING_ACCOUNT,
            'billing_account' => 'bg.13',
        ]);

        $resolved = $this->resolve($entry);

        $this->assertSame('M1407', $resolved->number);
        $this->assertSame(ProviderBillingAccountNumberResolver::SOURCE_LEVENT, $resolved->source);
    }

    /**
     * A row from before operation types existed derives nothing either.
     *
     * `operation_type` is null on entries captured before the classification
     * was added, and a null type is not evidence that a row was direct. The
     * allow-list is the two DIRECT operations by name, so the unknown case
     * fails closed — it could be a mailbox payment.
     */
    public function test_a_legacy_entry_with_no_operation_type_derives_nothing(): void
    {
        $entry = $this->entry([
            'starlink_account_id' => null,
            'acc_snapshot' => 'ACC-DF-44000001-40004-41',
            'operation_type' => null,
            'provider_login_snapshot' => 'ahmadsyria453@shamstar.site',
            'match_state' => ProviderBillingEntry::UNMATCHED,
        ]);

        $this->assertNull($this->resolve($entry)->number);
    }

    // ---- nothing to resolve -------------------------------------------------

    public function test_a_direct_entry_with_an_unknown_login_format_resolves_to_nothing(): void
    {
        $entry = $this->entry([
            'starlink_account_id' => null,
            'acc_snapshot' => 'ACC-DF-33000001-30003-31',
            'operation_type' => ProviderBillingEntry::OPERATION_NEW_ACTIVATION,
            'provider_login_snapshot' => 'someone@example.com',
            'match_state' => ProviderBillingEntry::UNMATCHED,
        ]);

        $resolved = $this->resolve($entry);

        $this->assertNull($resolved->number);
        $this->assertSame(ProviderBillingAccountNumberResolver::SOURCE_NOT_FOUND, $resolved->source);
    }

    public function test_a_direct_entry_with_no_login_snapshot_resolves_to_nothing(): void
    {
        $entry = $this->entry([
            'starlink_account_id' => null,
            'acc_snapshot' => 'ACC-DF-22000001-20002-21',
            'operation_type' => ProviderBillingEntry::OPERATION_NEW_ACTIVATION,
            'provider_login_snapshot' => null,
            'match_state' => ProviderBillingEntry::UNMATCHED,
        ]);

        $this->assertNull($this->resolve($entry)->number);
    }

    public function test_a_lookalike_domain_resolves_to_nothing(): void
    {
        $entry = $this->entry([
            'starlink_account_id' => null,
            'acc_snapshot' => 'ACC-DF-11000001-10001-11',
            'operation_type' => ProviderBillingEntry::OPERATION_NEW_ACTIVATION,
            'provider_login_snapshot' => 'ahmadsham204@shamstar.site.example.com',
            'match_state' => ProviderBillingEntry::UNMATCHED,
        ]);

        $this->assertNull($this->resolve($entry)->number);
    }

    public function test_case_and_whitespace_in_a_stored_login_still_resolve(): void
    {
        $entry = $this->entry([
            'starlink_account_id' => null,
            'acc_snapshot' => 'ACC-DF-99000001-90009-91',
            'operation_type' => ProviderBillingEntry::OPERATION_NEW_ACTIVATION,
            'provider_login_snapshot' => '  AhmadSyria62@ShamStar.Site ',
            'match_state' => ProviderBillingEntry::UNMATCHED,
        ]);

        $this->assertSame('62', $this->resolve($entry)->number);
    }

    // ---- it reaches the wire ------------------------------------------------

    public function test_the_ledger_carries_the_number_and_its_source(): void
    {
        $account = $this->account('453', 'ACC-DF-10000001-20002-31');
        $this->entry([
            'starlink_account_id' => $account->id,
            'acc_snapshot' => 'ACC-DF-10000001-20002-31',
        ]);
        $this->entry([
            'submission_uuid' => (string) Str::uuid(),
            'public_id' => (string) Str::ulid(),
            'starlink_account_id' => null,
            'acc_snapshot' => 'ACC-XYZ-DIRECT',
            'operation_type' => ProviderBillingEntry::OPERATION_NEW_ACTIVATION,
            'provider_login_snapshot' => 'ahmadsham204@shamstar.site',
            'billing_account' => null,
            'match_state' => ProviderBillingEntry::UNMATCHED,
        ]);

        $this->signInVerified($this->finance);
        $rows = $this->getJson('/api/accounts/provider-billing/entries?month=2026-09')
            ->assertOk()->json('data');

        $byAcc = collect($rows)->keyBy('acc');

        $this->assertSame('453', $byAcc['ACC-DF-10000001-20002-31']['account_number']);
        $this->assertSame('levent_match', $byAcc['ACC-DF-10000001-20002-31']['account_number_source']);
        $this->assertSame('M204', $byAcc['ACC-XYZ-DIRECT']['account_number']);
        $this->assertSame('provider_login', $byAcc['ACC-XYZ-DIRECT']['account_number_source']);
    }

    /**
     * Resolving the number does not widen what anybody can see.
     *
     * The account row is read to answer a question about a payment the caller
     * already holds. It must not become a way to pull rows the ledger scope
     * excluded, and it must not change how many entries come back.
     */
    public function test_the_field_adds_no_rows_to_the_ledger(): void
    {
        $account = $this->account('453', 'ACC-DF-10000001-20002-31');
        $this->entry([
            'starlink_account_id' => $account->id,
            'acc_snapshot' => 'ACC-DF-10000001-20002-31',
        ]);
        // An account nobody paid for. It must not appear.
        $this->account('999', 'ACC-DF-00000009-90000-99');

        $this->signInVerified($this->finance);
        $rows = $this->getJson('/api/accounts/provider-billing/entries?month=2026-09')
            ->assertOk()->json();

        $this->assertCount(1, $rows['data']);
        $this->assertSame(1, $rows['meta']['total']);
    }

    // ---- the export ---------------------------------------------------------

    /**
     * The file people actually reconcile against carries the same number.
     *
     * This is the reason the rule lives on the server. A number resolved in
     * React would be on the screen and absent from the spreadsheet — and the
     * spreadsheet is what gets compared to the supplier's invoice.
     */
    public function test_the_export_carries_the_number_and_its_source(): void
    {
        $account = $this->account('453', 'ACC-DF-10000001-20002-31');
        $this->entry([
            'starlink_account_id' => $account->id,
            'acc_snapshot' => 'ACC-DF-10000001-20002-31',
        ]);
        $this->entry([
            'public_id' => (string) Str::ulid(),
            'submission_uuid' => (string) Str::uuid(),
            'acc_snapshot' => 'ACC-ZZZ-DIRECT',
            'operation_type' => ProviderBillingEntry::OPERATION_NEW_ACTIVATION,
            'provider_login_snapshot' => 'ahmadsyria62@shamstar.site',
            'billing_account' => null,
            'match_state' => ProviderBillingEntry::UNMATCHED,
        ]);
        $this->entry([
            'public_id' => (string) Str::ulid(),
            'submission_uuid' => (string) Str::uuid(),
            'acc_snapshot' => 'ACC-QQQ-MAILBOX',
            'operation_type' => ProviderBillingEntry::OPERATION_BILLING_ACCOUNT,
            'provider_login_snapshot' => 'ahmadsyria453@shamstar.site',
            'match_state' => ProviderBillingEntry::UNMATCHED,
        ]);

        $rows = $this->exportRows();
        $header = $rows[0];
        $number = array_search('الرقم', $header, true);

        $this->assertIsInt($number, 'the export must carry الرقم');

        /*
         * `مصدر الرقم` used to be asserted here beside it.
         *
         * The provenance is still resolved, still on the ledger and still in
         * the API payload — it simply is not in the manager's file. Their
         * template has eleven columns and the source is a LEVANT diagnostic:
         * "this number came from a login rather than from a record" is
         * something the estate needs and a person reconciling an invoice does
         * not.
         *
         * The NUMBER itself is a manager column and keeps its assertions below.
         */
        $this->assertNotContains('مصدر الرقم', $header);

        $byAcc = [];
        foreach (array_slice($rows, 1) as $row) {
            $byAcc[$row[0]] = $row;
        }

        $this->assertSame('453', $byAcc['ACC-DF-10000001-20002-31'][$number]);
        // Derived from the login, and the file states the number either way —
        // the distinction between the two routes lives in the API.
        $this->assertSame('62', $byAcc['ACC-ZZZ-DIRECT'][$number]);
        // A mailbox row never derives a number from its login.
        $this->assertNull($byAcc['ACC-QQQ-MAILBOX'][$number]);
    }

    /**
     * The columns the owner's contract pins stay exactly where they were.
     *
     * `الرقم` is APPENDED. Adding it anywhere earlier would silently shift
     * every column after it in a file that other people's spreadsheets read by
     * position.
     */
    /**
     * The export's column contract, restated for the manager's template.
     *
     * This test asserted the OLD contract — ACC / المبلغ / تاريخ الاستحقاق /
     * حساب الفوترة / نوع العملية first, with حالة المطابقة at index 6 and
     * ملاحظة المورد at index 10. It is updated rather than deleted because the
     * reasoning still holds: this file is read by position elsewhere, and a
     * reordering must fail loudly here rather than be discovered by somebody
     * checking an invoice.
     *
     * What replaced it: the manager supplied an eleven-column template and it is
     * now the leading contract. Three headings moved meaning with it —
     * تاريخ الاستحقاق is the billing CYCLE's due date rather than the legacy
     * invoice scalar, شهر الفوترة is the cycle rather than the filing month, and
     * تاريخ دفع المورد is the LEVANT registration time rather than a provider
     * timestamp. `ملاحظة المورد` was renamed `ملاحظات` by that template.
     *
     * The full list and its per-column facts live in
     * `ProviderBillingManagerColumnsTest`; this keeps the local guard that the
     * leading columns have not drifted.
     */
    public function test_the_established_export_columns_do_not_move(): void
    {
        $this->entry();

        $header = $this->exportRows()[0];

        $this->assertSame(
            ['ACC', 'رمز الأمين', 'المبلغ بالدولار', 'تاريخ الاستحقاق', 'حساب الفوترة'],
            array_slice($header, 0, 5),
            'the manager template leads the file and is not reorderable',
        );
        $this->assertSame('نوع العملية', $header[5]);
        $this->assertSame('شهر الفوترة', $header[6]);
        $this->assertSame('الرقم', $header[7]);
        $this->assertSame('تاريخ دفع المورد', $header[8]);
        $this->assertSame('ملاحظات', $header[9], 'the supplier note keeps a manager column');
        $this->assertSame('سجله', $header[10]);
    }

    /**
     * The new column is written through the formula guard like every other.
     *
     * XLSX neutralises by TYPE rather than by rewriting the text: the value
     * stays byte-for-byte what was exported and is stored as a string, so
     * asserting the visible characters would prove nothing. The data type is
     * the whole guarantee.
     *
     * A derived number could never start with `=` — the parser emits digits or
     * `M` + digits — but a matched one comes straight out of
     * `starlink_accounts.account_number`, which has no grammar at the column
     * level and holds whatever an import or an operator put there.
     */
    public function test_the_number_column_is_written_through_the_formula_guard(): void
    {
        $account = StarlinkAccount::createWithNumber([
            'account_number' => '=cmd|calc', 'device_type' => 'standard',
            'acc_number' => 'ACC-DF-12121212-12121-21',
        ]);
        $this->entry([
            'starlink_account_id' => $account->id,
            'acc_snapshot' => 'ACC-DF-12121212-12121-21',
        ]);

        $sheet = $this->exportSheet();
        $header = $sheet->toArray(null, true, false, false)[0];
        $column = (int) array_search('الرقم', $header, true) + 1;
        $cell = $sheet->getCell([$column, 2]);

        $this->assertNotSame(DataType::TYPE_FORMULA, $cell->getDataType(), 'never a live formula');
        $this->assertSame(DataType::TYPE_STRING, $cell->getDataType());
        $this->assertSame('=cmd|calc', $cell->getValue(), 'the value is kept exactly, only defused');
    }

    // ---- helpers ------------------------------------------------------------

    /** @return list<list<string|null>> */
    private function exportRows(): array
    {
        return $this->exportSheet()->toArray(null, true, false, false);
    }

    private function exportSheet(): Worksheet
    {
        $this->signInVerified($this->finance);
        $response = $this->get('/api/accounts/provider-billing/export?month=2026-09');
        $response->assertOk();

        $path = tempnam(sys_get_temp_dir(), 'pbn').'.xlsx';
        file_put_contents($path, $response->streamedContent());

        $sheet = IOFactory::load($path)->getActiveSheet();
        @unlink($path);

        return $sheet;
    }

    private function resolve(ProviderBillingEntry $entry): object
    {
        return $this->resolver->resolve($entry);
    }

    private function account(string $number, string $acc): StarlinkAccount
    {
        return StarlinkAccount::createWithNumber([
            'account_number' => $number,
            'device_type' => str_starts_with($number, 'M') ? 'mini' : 'standard',
            'acc_number' => $acc,
        ]);
    }

    /** @param array<string,mixed> $overrides */
    private function entry(array $overrides = []): ProviderBillingEntry
    {
        $entry = new ProviderBillingEntry;
        foreach (array_merge([
            'public_id' => (string) Str::ulid(),
            'submission_uuid' => (string) Str::uuid(),
            'starlink_account_id' => null,
            'acc_snapshot' => 'ACC-DF-10000001-20002-31',
            'billing_account' => 'bg.6',
            'account_billing_account_snapshot' => null,
            'amount_usd' => '10.00',
            'billing_month' => '2026-09',
            'due_date' => '2026-09-06',
            'operation_type' => ProviderBillingEntry::OPERATION_BILLING_ACCOUNT,
            'provider_login_snapshot' => null,
            'match_state' => ProviderBillingEntry::MATCHED,
            'recorded_by_user_id' => $this->finance->id,
            'recorded_at' => now(),
        ], $overrides) as $key => $value) {
            $entry->{$key} = $value;
        }
        $entry->save();

        return $entry;
    }
}
