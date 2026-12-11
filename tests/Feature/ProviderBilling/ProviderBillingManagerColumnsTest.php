<?php

declare(strict_types=1);

namespace Tests\Feature\ProviderBilling;

use App\Models\User;
use App\Modules\Accounts\Models\ProviderBillingCapturer;
use App\Modules\Accounts\Models\ProviderBillingEntry;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Console\GrantExplicitPermissionCommand;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Concerns\EnrolsTwoFactor;
use Tests\TestCase;

/**
 * The eleven columns the manager reconciles against, in their order.
 *
 * The order is a contract with a person reading a spreadsheet, not with a
 * parser, so it is asserted as a list rather than by position lookups — a
 * reordering has to fail loudly here rather than be discovered by somebody
 * checking an invoice.
 *
 * ## The two columns that changed meaning
 *
 * `شهر الفوترة` is now the billing CYCLE — the oldest failure after the last
 * success — and no longer `billing_month`, which is the month the money is
 * filed under. `تاريخ الاستحقاق` is the cycle joined to the account's own
 * billing day, and no longer the legacy invoice-date scalar.
 *
 * ## The column that is deliberately NOT the provider's timestamp
 *
 * `تاريخ دفع المورد` is the LEVANT registration time. The supplier registers
 * every device first and pays Starlink half an hour later, so the provider's
 * own payment timestamp does not exist when the row is written — and once it
 * does, it must not rewrite this column.
 */
final class ProviderBillingManagerColumnsTest extends TestCase
{
    use EnrolsTwoFactor;
    use RefreshDatabase;

    private const EXPORT = '/api/accounts/provider-billing/export';

    private const MONTH = '2026-09';

    /** The manager's template, exactly. */
    private const MANAGER_COLUMNS = [
        'ACC',
        'رمز الأمين',
        'المبلغ بالدولار',
        'تاريخ الاستحقاق',
        'حساب الفوترة',
        'نوع العملية',
        'شهر الفوترة',
        'الرقم',
        'تاريخ دفع المورد',
        'ملاحظات',
        'سجله',
    ];

    private User $finance;

    protected function setUp(): void
    {
        parent::setUp();

        $this->finance = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);
        $this->grant($this->finance, PlatformPermissionService::PROVIDER_BILLING_VIEW);
    }

    // ---- the contract --------------------------------------------------------

    /**
     * The manager's template IS the file — eleven columns, nothing after them.
     *
     * This asserted the eleven were FIRST and allowed LEVANT columns after.
     * That was wrong about the contract: the manager reconciles against a
     * template with exactly these columns, and a file with fourteen more
     * technical ones is a file they have to edit before using. The internal
     * values still exist in the database and on the website's detail surfaces;
     * they are simply not this export.
     */
    public function test_the_export_is_exactly_the_managers_eleven_columns(): void
    {
        $this->entry();

        $header = $this->header();

        $this->assertSame(self::MANAGER_COLUMNS, $header);
        $this->assertCount(11, $header);
    }

    /**
     * @return array<string,array{0:string}>
     *
     * Every one of these was an exported column and is now deliberately absent.
     * Named individually rather than counted, because a count alone would pass
     * if eleven technical columns replaced eleven business ones.
     */
    public static function columnsTheManagerDoesNotWant(): array
    {
        return [
            'the legacy invoice due date' => ['استحقاق الفاتورة (قديم)'],
            "Starlink's own payment instant" => ['تاريخ الدفع لدى Starlink'],
            'the registration day' => ['يوم التسجيل'],
            'the registration month' => ['شهر التسجيل'],
            'the provider amount' => ['مبلغ المورد'],
            'the account currency' => ['عملة الحساب'],
            'the match state' => ['حالة المطابقة'],
            'the number source' => ['مصدر الرقم'],
            'the cycle diagnostic' => ['حالة تحديد الدورة'],
            'the billing day' => ['يوم الفوترة'],
            'the invoice numbers' => ['أرقام الفواتير'],
            'the invoice due dates' => ['تواريخ استحقاق الفواتير'],
            'the attribution state' => ['حالة ربط الفاتورة'],
        ];
    }

    #[DataProvider('columnsTheManagerDoesNotWant')]
    public function test_no_technical_column_reaches_the_manager_file(string $label): void
    {
        $this->entry();

        $this->assertNotContains($label, $this->header());
    }

    /**
     * There is ONE operational due date, and it is the cycle's.
     *
     * The file used to carry `تاريخ الاستحقاق` and `استحقاق الفاتورة (قديم)`
     * side by side — two columns with the same word in them, disagreeing. The
     * legacy scalar is invoice evidence and often names the invoice a payment
     * provably did NOT settle; beside the operational date it read as a
     * contradiction nobody could resolve from the file.
     */
    public function test_only_the_operational_due_date_is_exported(): void
    {
        $this->entry([
            'billing_due_date' => '2026-08-11',
            // The legacy scalar, deliberately different and deliberately absent.
            'due_date' => '2026-10-07',
        ]);

        $header = $this->header();
        $row = $this->firstRow();

        $this->assertSame(1, count(array_filter(
            $header,
            static fn (string $h): bool => str_contains($h, 'استحقاق'),
        )), 'more than one due-date column reached the file');

        $this->assertSame('2026-08-11', $row[3]);
        $this->assertNotContains('2026-10-07', $row, 'the legacy due date was exported');
    }

    /**
     * The misleading invoice-period classification is gone from the file.
     *
     * «فاتورة سابقة / الشهر الحالي / لاحقة» described a relationship between an
     * invoice date and the month the row was filed in, and produced confident
     * "later / October" labels on ordinary payments. A future invoice cannot be
     * paid, so the classification had no business meaning to begin with.
     */
    public function test_the_invoice_period_classification_is_not_exported(): void
    {
        $this->entry();

        $header = $this->header();

        $this->assertNotContains('فترات الفواتير', $header);
        foreach ($header as $label) {
            $this->assertStringNotContainsString('فاتورة سابقة', $label);
            $this->assertStringNotContainsString('فاتورة لاحقة', $label);
        }
    }

    /**
     * 21:05 on 11 September on the business calendar (Europe/Istanbul,
     * +03:00), stored as the application stores instants. This was
     * `21:05:00` stored in UTC until the file's date moved onto the business
     * calendar — which is 00:05 on the 12th for the supplier and would now,
     * correctly, export as the 12th.
     */
    private const REGISTERED_AT = '2026-09-11 18:05:00';

    // ---- the values ----------------------------------------------------------

    public function test_each_manager_column_carries_its_own_fact(): void
    {
        // An administrator, who holds `sensitive-fields.view` by role and is
        // therefore the only reader who sees رمز الأمين filled in.
        $this->finance = $this->admin();
        $this->account('453', ameen: 'AM-00042');

        $this->entry([
            'amount_usd' => '115.00',
            'billing_due_date' => '2026-08-11',
            'billing_account' => 'bg.10',
            'operation_type' => ProviderBillingEntry::OPERATION_BILLING_ACCOUNT,
            'billing_period_month' => '2026-08',
            'supplier_note' => 'باقة نادرة',
            'recorded_at' => self::REGISTERED_AT,
        ]);

        $row = $this->firstRow();

        $this->assertSame('ACC-DF-1', $row[0], 'ACC');
        $this->assertSame('AM-00042', $row[1], 'رمز الأمين');
        $this->assertSame('115.00', $row[2], 'المبلغ بالدولار');
        $this->assertSame('2026-08-11', $row[3], 'تاريخ الاستحقاق');
        $this->assertSame('bg.10', $row[4], 'حساب الفوترة');
        $this->assertSame('حساب فوترة', $row[5], 'نوع العملية');
        $this->assertSame('أغسطس 2026', $row[6], 'شهر الفوترة');
        $this->assertSame('453', $row[7], 'الرقم');
        $this->assertStringStartsWith('2026-09-11', $row[8], 'تاريخ دفع المورد');
        $this->assertSame('باقة نادرة', $row[9], 'ملاحظات');
        $this->assertSame($this->finance->name, $row[10], 'سجله');
    }

    /**
     * No raw English enum reaches a file a manager reads.
     *
     * `نوع العملية` already went through the Arabic labels; the cycle month was
     * still emitted as the internal `2026-08`, which is a storage format rather
     * than something anybody writes on an invoice.
     */
    public function test_the_export_carries_no_raw_internal_values(): void
    {
        $this->entry([
            'operation_type' => ProviderBillingEntry::OPERATION_NEW_ACTIVATION,
            'billing_period_month' => '2026-08',
        ]);

        $row = $this->firstRow();

        $this->assertSame('تفعيل جديد', $row[5], 'the operation is a raw enum');
        $this->assertSame('أغسطس 2026', $row[6], 'the cycle month is an internal format');

        foreach (['new_activation', 'transfer_or_renewal', 'billing_account',
            'attributed', 'unavailable', 'matched', 'unmatched', 'resolved', 'unresolved',
            '2026-08', 'levent_match'] as $raw) {
            $this->assertNotContains($raw, $row, "the raw value `{$raw}` reached the file");
        }
    }

    /** The other operations use the same established labels. */
    public function test_every_operation_is_exported_in_arabic(): void
    {
        foreach ([
            ProviderBillingEntry::OPERATION_NEW_ACTIVATION => 'تفعيل جديد',
            ProviderBillingEntry::OPERATION_TRANSFER_OR_RENEWAL => 'نقل أو تجديد',
            ProviderBillingEntry::OPERATION_BILLING_ACCOUNT => 'حساب فوترة',
        ] as $operation => $label) {
            ProviderBillingEntry::query()->forceDelete();
            $this->entry(['operation_type' => $operation]);

            $this->assertSame($label, $this->firstRow()[5]);
        }
    }

    /**
     * شهر الفوترة is the CYCLE, not the month the money was filed in.
     *
     * They differ on every row the supplier registers, because registration
     * happens in the month AFTER the cycle that is being paid for. A column
     * showing the filing month would tell the manager the payment was for
     * September when it settles an August cycle.
     */
    public function test_the_cycle_month_is_exported_not_the_filing_month(): void
    {
        $this->entry([
            'billing_month' => '2026-09',
            'billing_period_month' => '2026-08',
        ]);

        // Arabic, because a manager reads this file. The INTERNAL value is
        // still `2026-08`; only the presentation changed.
        $this->assertSame('أغسطس 2026', $this->firstRow()[6]);
    }

    /** An unresolved cycle exports blank rather than a guess. */
    public function test_an_unresolved_cycle_exports_an_empty_month_and_due_date(): void
    {
        $this->entry([
            'billing_month' => '2026-09',
            'billing_period_month' => null,
            'billing_due_date' => null,
        ]);

        $row = $this->firstRow();

        $this->assertSame('', $row[3], 'تاريخ الاستحقاق was filled in');
        $this->assertSame('', $row[6], 'شهر الفوترة was filled in');
    }

    // ---- D14-D17. the registration timestamp ---------------------------------

    /**
     * تاريخ دفع المورد is when the SUPPLIER REGISTERED with LEVANT.
     *
     * An internal accounting convention, and deliberately allowed to precede the
     * Starlink payment: the supplier registers every device between 21:00 and
     * 21:30 and pays the whole mailbox at 21:35.
     */
    public function test_the_supplier_payment_date_is_the_levent_registration_time(): void
    {
        $this->entry([
            'recorded_at' => self::REGISTERED_AT,
            'provider_paid_at' => null,
            'paid_on' => '2026-09-11',
        ]);

        /*
         * The EXACT value, not a prefix. This asserted
         * `assertStringStartsWith('2026-09-11', …)`, which passes on
         * `2026-09-11` and on `2026-09-11 21:05:00` alike — so it could not see
         * the column's granularity at all, and the date-only rule it now guards
         * would have been invisible to it either way.
         */
        $this->assertSame('2026-09-11', $this->firstRow()[8], 'the registration TIME reached the manager file');
    }

    /**
     * A provider payment that lands later does NOT rewrite it.
     *
     * The row is the supplier's registration, and re-dating it to the moment
     * Starlink settled would move it off the working session it belongs to and
     * out of the day the supplier reconciles against.
     */
    /**
     * The file's registration DAY is the business calendar's. A supplier
     * registering at 00:30 on 1 October locally — 21:30 on 30 September in
     * UTC — is on the 1 October invoice, and the file says so.
     */
    public function test_the_registration_day_is_the_business_calendar_s(): void
    {
        $this->entry([
            'recorded_at' => '2026-09-30 21:30:00',
            'provider_paid_at' => null,
            'paid_on' => '2026-10-01',
            'billing_month' => '2026-10',
        ]);

        $this->assertSame('2026-10-01', $this->firstRow('2026-10')[8], 'the UTC day leaked into the file');
    }

    public function test_a_later_provider_payment_does_not_rewrite_the_registration_date(): void
    {
        $this->entry([
            'recorded_at' => self::REGISTERED_AT,
            /*
             * The provider settled on the FOLLOWING DAY.
             *
             * It used to be 23:45 on the 11th, which discriminated only while
             * the column carried a clock time: now that it is a date, both
             * instants would render as 2026-09-11 and the test would pass
             * whether or not the provider timestamp had replaced the
             * registration one. A different day is what keeps it able to fail.
             */
            'provider_paid_at' => '2026-09-12 00:15:00',
            'paid_on' => '2026-09-11',
        ]);

        $this->assertSame(
            '2026-09-11',
            $this->firstRow()[8],
            'the provider timestamp replaced the registration date',
        );
    }

    // ---- رمز الأمين is a SENSITIVE field --------------------------------------

    /**
     * The supplier gets the column and not its contents.
     *
     * `ameen_code` is in `StarlinkAccount::SENSITIVE_FIELDS` and
     * `starlink-accounts.sensitive-fields.view` was deliberately revoked from
     * the `billing` role — the supplier's — because it exposes the estate's
     * financial columns. The manager's template needs the column; an external
     * party reading this file must not be given the value through it.
     *
     * The column stays so the file's shape is one contract for everybody.
     */
    public function test_the_ameen_code_is_withheld_from_a_caller_without_the_sensitive_permission(): void
    {
        $supplier = User::factory()->create(['role' => User::ROLE_BILLING]);
        $this->grant($supplier, PlatformPermissionService::PROVIDER_BILLING_CAPTURE);
        ProviderBillingCapturer::query()->create([
            'user_id' => $supplier->id, 'billing_account' => 'bg.10', 'is_active' => true,
        ]);

        $this->account('453', ameen: 'AM-00042');
        $this->entry(['billing_account' => 'bg.10']);

        $rows = $this->rowsFor($supplier);

        $this->assertSame('رمز الأمين', $rows[0][1], 'the column itself must still be there');
        $this->assertSame('', $rows[1][1], 'a sensitive field reached a supplier export');
        // The control: they still get the rest of the row.
        $this->assertSame('ACC-DF-1', $rows[1][0]);
    }

    /**
     * Finance SEES رمز الأمين, in the file and on the page.
     *
     * This test asserted the opposite. It was written when `finance` held only
     * `provider-billing.view` and `provider-billing.evidence.manage`, and it
     * pinned the consequence rather than endorsing it: the people who reconcile
     * this file saw the column empty.
     *
     * The owner has since ruled on the boundary. Finance sits ABOVE the
     * supplier in this workflow — it reviews and corrects what the supplier
     * recorded — so it must see everything the supplier sees and more, and the
     * account's identifier in الأمين is exactly what a reconciliation is done
     * against. `starlink-accounts.sensitive-fields.view` is the canonical
     * permission for that field and is now a `finance` role default; a second
     * Ameen-only key would have been a redundant permission invented to avoid
     * the correct one.
     */
    public function test_finance_sees_the_ameen_code_in_the_export(): void
    {
        $finance = $this->financeUser();

        $this->account('453', ameen: 'AM-00042');
        $this->entry();

        $rows = $this->rowsFor($finance);

        $this->assertSame('رمز الأمين', $rows[0][1]);
        $this->assertSame('AM-00042', $rows[1][1], 'finance cannot reconcile against a blank column');
    }

    /** And on the website ledger, which is the surface they work from daily. */
    public function test_finance_sees_the_ameen_code_in_the_website_ledger(): void
    {
        $finance = $this->financeUser();

        $this->account('453', ameen: 'AM-00042');
        $this->entry();

        $this->signedIn($finance)
            ->getJson('/api/accounts/provider-billing/entries?month='.self::MONTH)
            ->assertOk()
            ->assertJsonPath('data.0.ameen_code', 'AM-00042');
    }

    /**
     * Finance did not become an administrator.
     *
     * The grant is one key, and it gates a FIELD rather than a surface. Every
     * account-module route also requires `starlink-accounts.view`, which
     * `finance` does not hold — so the new permission confers nothing outside
     * Provider Billing, and this is the assertion that keeps it that way.
     *
     * Without this, "give Finance what it needs" drifts into a second admin
     * role one reasonable-sounding grant at a time.
     */
    public function test_finance_still_cannot_reach_the_account_module(): void
    {
        $finance = $this->financeUser();

        $this->signedIn($finance)->getJson('/api/accounts/starlink-accounts')->assertStatus(403);
        $this->signedIn($finance)->get('/api/accounts/starlink-accounts-export')->assertStatus(403);
    }

    /**
     * The supplier is still withheld, and that is the boundary that matters.
     *
     * `sensitive-fields.view` was deliberately revoked from `billing` because it
     * exposes the estate's financial columns, and `billing` is the EXTERNAL
     * supplier. Raising Finance must not raise them with it.
     */
    public function test_the_supplier_is_still_withheld_after_finance_was_raised(): void
    {
        $supplier = User::factory()->create(['role' => User::ROLE_BILLING]);
        $this->grant($supplier, PlatformPermissionService::PROVIDER_BILLING_CAPTURE);
        ProviderBillingCapturer::query()->create([
            'user_id' => $supplier->id, 'billing_account' => 'bg.10', 'is_active' => true,
        ]);

        $this->account('453', ameen: 'AM-00042');
        $this->entry(['billing_account' => 'bg.10']);

        $rows = $this->rowsFor($supplier);

        $this->assertSame('رمز الأمين', $rows[0][1]);
        $this->assertSame('', $rows[1][1], 'the supplier gained a sensitive field');
    }

    /**
     * An ordinary employee holding only `provider-billing.view` gains nothing.
     *
     * The unrelated-role control. The grant is attached to the `finance` ROLE,
     * so a reader who reaches the same page by a per-person permission is
     * unaffected — which is what stops "can read the ledger" from quietly
     * becoming "can read the estate's sensitive columns".
     */
    public function test_an_unrelated_role_gains_nothing_from_the_finance_grant(): void
    {
        $this->account('453', ameen: 'AM-00042');
        $this->entry();

        // `$this->finance` is a plain employee with `provider-billing.view`.
        $this->assertSame('', $this->firstRow()[1]);
    }

    /** And a caller who may see sensitive fields gets it. */ /** And a caller who may see sensitive fields gets it. */
    public function test_the_ameen_code_is_present_for_a_caller_with_the_sensitive_permission(): void
    {
        $this->finance = $this->admin();
        $this->account('453', ameen: 'AM-00042');
        $this->entry();

        $this->assertSame('AM-00042', $this->firstRow()[1]);
    }

    /** An entry that matched no account has no Ameen code and says so with a blank. */
    public function test_an_unmatched_entry_exports_an_empty_ameen_code(): void
    {
        $this->finance = $this->admin();
        $this->entry();

        $this->assertSame('', $this->firstRow()[1]);
    }

    // ---- رمز الأمين on a row with no linked account -------------------------

    /**
     * A new activation resolves its Ameen code through the number it displays.
     *
     * The bug from the real export. A direct capture has `billing_account` NULL
     * and frequently no linked `StarlinkAccount` — the ACC was captured before
     * Data Entry created the record, or the ACC moved — so both existing routes
     * (the stored link, then an exact `acc_number` match) miss and the cell came
     * back blank.
     *
     * But the row already RESOLVES and displays الرقم, and that is
     * `starlink_accounts.account_number`. The Ameen codes for all five thousand
     * accounts are already imported against exactly that key, so the data was
     * never missing — only unreachable by the two routes the resolver knew.
     */
    public function test_a_direct_row_resolves_ameen_through_its_resolved_number(): void
    {
        $this->finance = $this->admin();

        // The account exists with its Ameen code, and carries a DIFFERENT ACC —
        // so neither the stored link nor an ACC match can find it.
        $account = StarlinkAccount::createWithNumber([
            'account_number' => 'M590', 'device_type' => 'mini',
        ]);
        $account->forceFill(['acc_number' => 'ACC-SOMETHING-ELSE', 'ameen_code' => 'AM-M590'])->save();

        $this->entry([
            'acc_snapshot' => 'ACC-ZZZ-DIRECT',
            'billing_account' => null,
            'starlink_account_id' => null,
            'operation_type' => ProviderBillingEntry::OPERATION_NEW_ACTIVATION,
            // The login the number is derived from: `M` + digits.
            'provider_login_snapshot' => 'ahmadsham590@shamstar.site',
            'match_state' => ProviderBillingEntry::UNMATCHED,
        ]);

        $row = $this->firstRow();

        $this->assertSame('M590', $row[7], 'الرقم did not resolve');
        $this->assertSame('AM-M590', $row[1], 'the Ameen code is still blank for a direct row');
    }

    /** The same route works for a plain numeric account number. */
    public function test_a_numeric_resolved_number_reaches_its_ameen_code(): void
    {
        $this->finance = $this->admin();

        $account = StarlinkAccount::createWithNumber([
            'account_number' => '1047', 'device_type' => 'standard',
        ]);
        $account->forceFill(['ameen_code' => 'AM-1047'])->save();

        $this->entry([
            'acc_snapshot' => 'ACC-ZZZ-OTHER',
            'billing_account' => null,
            'starlink_account_id' => null,
            'operation_type' => ProviderBillingEntry::OPERATION_TRANSFER_OR_RENEWAL,
            'provider_login_snapshot' => 'ahmadsyria1047@shamstar.site',
            'match_state' => ProviderBillingEntry::UNMATCHED,
        ]);

        $row = $this->firstRow();

        $this->assertSame('1047', $row[7]);
        $this->assertSame('AM-1047', $row[1]);
    }

    /**
     * The stored link still wins.
     *
     * The new route is a FALLBACK and must not overtake the two that describe
     * this row directly — a transfer moves an ACC, and the linked account is
     * still the account this payment was for.
     */
    public function test_the_linked_account_still_wins_over_the_number_route(): void
    {
        $this->finance = $this->admin();

        $linked = $this->account('453', ameen: 'AM-LINKED');
        // A different account happens to carry the number the login derives.
        $other = StarlinkAccount::createWithNumber([
            'account_number' => 'M999', 'device_type' => 'mini',
        ]);
        $other->forceFill(['ameen_code' => 'AM-OTHER'])->save();

        $this->entry([
            'starlink_account_id' => $linked->id,
            'provider_login_snapshot' => 'ahmadsham999@shamstar.site',
        ]);

        $this->assertSame('AM-LINKED', $this->firstRow()[1]);
    }

    /**
     * Ambiguity cannot arise, and that is a database guarantee.
     *
     * The resolver refuses to answer when two accounts share a number, because
     * a wrong Ameen code in a reconciliation column is worse than an empty one:
     * an empty cell is visibly missing and a wrong one is not.
     *
     * That branch is defence in depth rather than a reachable path —
     * `starlink_accounts.account_number` is UNIQUE (the 2026-07-15 table
     * migration), which is what this asserts. Writing the test as "two
     * accounts, expect blank" was impossible for exactly that reason, and a
     * test that cannot construct its own premise proves nothing.
     *
     * The same shape as `acc_number` beside it, for the same reason.
     */
    public function test_two_accounts_cannot_share_a_number(): void
    {
        StarlinkAccount::createWithNumber(['account_number' => 'M590', 'device_type' => 'mini']);

        $this->expectException(UniqueConstraintViolationException::class);

        StarlinkAccount::createWithNumber(['account_number' => 'M590', 'device_type' => 'mini']);
    }

    /** A number nothing matches stays blank — no prefix or fuzzy fallback. */
    public function test_an_unmatched_number_produces_no_ameen_code(): void
    {
        $this->finance = $this->admin();

        // A near miss on purpose: `M59` must never answer for `M590`.
        $account = StarlinkAccount::createWithNumber([
            'account_number' => 'M59', 'device_type' => 'mini',
        ]);
        $account->forceFill(['ameen_code' => 'AM-NEAR'])->save();

        $this->entry([
            'acc_snapshot' => 'ACC-ZZZ-NOMATCH',
            'billing_account' => null,
            'starlink_account_id' => null,
            'operation_type' => ProviderBillingEntry::OPERATION_NEW_ACTIVATION,
            'provider_login_snapshot' => 'ahmadsham590@shamstar.site',
            'match_state' => ProviderBillingEntry::UNMATCHED,
        ]);

        $this->assertSame('', $this->firstRow()[1]);
    }

    /** And the supplier still sees none of it, whichever route resolved it. */
    public function test_the_supplier_is_withheld_on_the_number_route_too(): void
    {
        $supplier = User::factory()->create(['role' => User::ROLE_BILLING]);
        $this->grant($supplier, PlatformPermissionService::PROVIDER_BILLING_CAPTURE);
        ProviderBillingCapturer::query()->create([
            'user_id' => $supplier->id, 'billing_account' => 'bg.10', 'is_active' => true,
        ]);

        $account = StarlinkAccount::createWithNumber([
            'account_number' => 'M590', 'device_type' => 'mini',
        ]);
        $account->forceFill(['ameen_code' => 'AM-M590'])->save();

        $this->entry([
            'billing_account' => 'bg.10',
            'starlink_account_id' => null,
            'provider_login_snapshot' => 'ahmadsham590@shamstar.site',
        ]);

        $this->assertSame('', $this->rowsFor($supplier)[1][1]);
    }

    // ---- helpers -------------------------------------------------------------

    /** @return list<string> */
    private function header(): array
    {
        return $this->rowsFor($this->finance)[0];
    }

    /** @return list<string> */
    private function firstRow(string $month = self::MONTH): array
    {
        return $this->rowsFor($this->finance, $month)[1];
    }

    /** @return list<list<string>> */
    private function rowsFor(User $actor, string $month = self::MONTH): array
    {
        $response = $this->signedIn($actor)->get(self::EXPORT.'?month='.$month);
        $response->assertOk();

        $path = tempnam(sys_get_temp_dir(), 'pbm').'.xlsx';
        file_put_contents($path, $response->streamedContent());
        $sheet = IOFactory::load($path)->getActiveSheet();
        $rows = $sheet->toArray(null, true, false, false);
        @unlink($path);

        return array_map(
            static fn (array $r): array => array_map(static fn ($c): string => (string) $c, $r),
            $rows,
        );
    }

    private function account(string $number, string $ameen): StarlinkAccount
    {
        $account = StarlinkAccount::createWithNumber([
            'account_number' => $number,
            'device_type' => 'standard',
        ]);
        // Financial category, so never mass-assignable.
        $account->forceFill(['acc_number' => 'ACC-DF-1', 'ameen_code' => $ameen])->save();

        return $account;
    }

    /** @param array<string,mixed> $overrides */
    private function entry(array $overrides = []): ProviderBillingEntry
    {
        $entry = new ProviderBillingEntry;
        foreach (array_merge([
            'public_id' => (string) Str::ulid(),
            'submission_uuid' => (string) Str::uuid(),
            'acc_snapshot' => 'ACC-DF-1',
            'billing_account' => 'bg.10',
            'amount_usd' => '115.00',
            'billing_month' => self::MONTH,
            'paid_on' => '2026-09-11',
            'due_date' => '2026-09-13',
            'billing_period_month' => '2026-08',
            'billing_due_date' => '2026-08-11',
            'billing_day_of_month' => 11,
            'match_state' => ProviderBillingEntry::MATCHED,
            'recorded_by_user_id' => $this->finance->id,
            'recorded_at' => self::REGISTERED_AT,
        ], $overrides) as $key => $value) {
            $entry->{$key} = $value;
        }
        $entry->save();

        return $entry;
    }

    /** A Finance user: the role's own defaults, nothing granted by hand. */
    private function financeUser(): User
    {
        return User::factory()->create(['role' => User::ROLE_FINANCE]);
    }

    /** An administrator: holds `provider-billing.view` and `sensitive-fields.view` by role. */
    private function admin(): User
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

        return $admin->fresh();
    }

    private function grant(User $user, string $permission): void
    {
        app(PlatformPermissionService::class)->bootstrapGrant(
            $user->fresh(), $permission, new GrantExplicitPermissionCommand,
        );
    }

    private function signedIn(User $user): self
    {
        $this->signInVerified($user);

        return $this;
    }
}
