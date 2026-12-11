<?php

declare(strict_types=1);

namespace Tests\Feature\ProviderBilling;

use App\Models\User;
use App\Modules\Accounts\Models\ProviderBillingCapturer;
use App\Modules\Accounts\Models\ProviderBillingEntry;
use App\Modules\Accounts\Models\ProviderBillingEntryInvoice;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Console\GrantExplicitPermissionCommand;
use App\Platform\Tokens\Services\PairingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Concerns\EnrolsTwoFactor;
use Tests\TestCase;

/**
 * Capture, end to end, with the invoice the payment actually settled.
 *
 * ## The defect this closes
 *
 * `due_date` was the account's `nextDueDate` — the invoice coming NEXT, which
 * is the one invoice a payment provably did not settle. The evidence is
 * unambiguous: an account whose `nextDueDate` is 9 October made a payment on 9
 * September that Starlink attributes to an invoice due 9 September. The ledger
 * stored 9 October.
 *
 * That is why September's workspace showed October dates, and why the day cards
 * offered a `7` that was 7 October rather than 7 September.
 *
 * Now the invoice states its own due date and the parent follows it.
 */
final class ProviderBillingInvoiceAttributionTest extends TestCase
{
    use EnrolsTwoFactor;
    use RefreshDatabase;

    private const CAPTURE = '/api/starlink/provider-billing/entries';

    private const MAILBOX = 'bg.9';

    /** The provider login the mailbox is derived from — `bg-9` maps to `bg.9`. */
    private const LOGIN = 'bg-9@example.test';

    private const ACC = 'ACC-DF-10000001-20002-31';

    private const PAY = '11111111-2222-4333-8444-555555555555';

    private const OTHER_ACC = 'ACC-DF-20000002-30003-41';

    private const OTHER_PAY = '99999999-8888-4777-8666-555555555555';

    /**
     * The instant every test here runs at, frozen before anything is created —
     * the provider payment's own moment, which several tests also travel to.
     *
     * The ledger is read for `month=2026-09` and a capture with no verified
     * payment is filed on the Europe/Istanbul day it is made, so on the real
     * clock those tests passed only in September 2026. The ones that travelled
     * passed only after 8 September 2026: their token was issued in `setUp()`
     * for a day of the REAL clock and travel can carry the test past it.
     */
    private const NOW = '2026-09-09 12:48:00';

    private User $supplier;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(self::NOW);

        RateLimiter::clear('starlink-ops:1');
        Cache::flush();

        $this->supplier = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);
        app(PlatformPermissionService::class)->bootstrapGrant(
            $this->supplier,
            PlatformPermissionService::PROVIDER_BILLING_CAPTURE,
            new GrantExplicitPermissionCommand,
        );
        ProviderBillingCapturer::query()->create([
            'user_id' => $this->supplier->id,
            'billing_account' => self::MAILBOX,
            'is_active' => true,
        ]);

        $this->token = $this->supplier->createToken('supplier', [
            PairingService::TOKEN_ABILITY,
            PairingService::PROVIDER_BILLING_ABILITY,
        ], now()->addDay())->plainTextToken;
    }

    // ---- the date fix -------------------------------------------------------

    /**
     * The billing HAR's exact situation, synthesised.
     *
     * `nextDueDate` 2026-10-09 is what the extension used to send. The payment
     * settled the invoice due 2026-09-09, and that is what is stored.
     */
    public function test_the_stored_due_date_becomes_the_paid_invoices_own(): void
    {
        $this->capture([
            // What the old extension sent: the NEXT invoice's date.
            'due_date' => '2026-10-09',
            'provider_payment' => $this->payment(['INV-SYNTH-SEP-1']),
            'provider_invoices' => [$this->invoice('INV-SYNTH-SEP-1', '2026-09-09')],
        ])->assertStatus(201);

        $entry = ProviderBillingEntry::query()->sole();

        $this->assertSame('2026-09-09', $entry->due_date->toDateString(),
            'the paid invoice decides, not the account nextDueDate');
        $this->assertSame(ProviderBillingEntry::ATTRIBUTION_ATTRIBUTED, $entry->invoice_attribution_state);

        $invoice = $entry->invoices()->sole();
        $this->assertSame('INV-SYNTH-SEP-1', $invoice->invoice_number);
        $this->assertSame('2026-09-09', $invoice->invoice_due_at->toDateString());
    }

    /**
     * The business case: April settled in September.
     *
     * `billing_month` stays September — that rule is approved and untouched,
     * because it answers "when did we incur this cost". The invoice stays April,
     * because it answers "which invoice was paid". Two facts, two fields.
     */
    public function test_an_old_invoice_paid_now_keeps_september_money_and_an_april_invoice(): void
    {
        $this->travelTo('2026-09-09 12:48:00');

        $this->capture([
            'due_date' => '2026-10-09',
            'provider_payment' => $this->payment(['INV-SYNTH-APR-1']),
            'provider_invoices' => [$this->invoice('INV-SYNTH-APR-1', '2026-04-09')],
        ])->assertStatus(201);

        $entry = ProviderBillingEntry::query()->sole();

        $this->assertSame('2026-09', $entry->billing_month, 'the cost was incurred in September');
        $this->assertSame('2026-04-09', $entry->due_date->toDateString(), 'the invoice was April');
    }

    /**
     * A future invoice stays a future invoice.
     *
     * Paying ahead is legitimate. The row belongs to September's workspace and
     * the invoice is still October — nothing relabels it to make the two agree.
     */
    public function test_an_invoice_due_next_month_is_never_relabelled(): void
    {
        $this->travelTo('2026-09-09 12:48:00');

        $this->capture([
            'due_date' => '2026-10-09',
            'provider_payment' => $this->payment(['INV-SYNTH-OCT-1']),
            'provider_invoices' => [$this->invoice('INV-SYNTH-OCT-1', '2026-10-09')],
        ])->assertStatus(201);

        $entry = ProviderBillingEntry::query()->sole();

        $this->assertSame('2026-09', $entry->billing_month);
        $this->assertSame('2026-10-09', $entry->due_date->toDateString());
    }

    // ---- one payment, several invoices --------------------------------------

    public function test_one_payment_settling_two_invoices_stays_one_row(): void
    {
        $this->capture([
            'amount_usd' => '190',
            'due_date' => '2026-09-09',
            'provider_payment' => $this->payment(['INV-SYNTH-APR-1', 'INV-SYNTH-MAY-1'], '190'),
            'provider_invoices' => [
                $this->invoice('INV-SYNTH-APR-1', '2026-04-09', '95'),
                $this->invoice('INV-SYNTH-MAY-1', '2026-05-09', '95'),
            ],
        ])->assertStatus(201);

        $this->assertSame(1, ProviderBillingEntry::query()->count(), 'one payment is one row');

        $entry = ProviderBillingEntry::query()->sole();

        $this->assertSame('190.00', $entry->amount_usd, 'the amount is never multiplied by invoices');
        $this->assertCount(2, $entry->invoices);

        // Two invoice dates and one payment. `due_date` holds the earliest of
        // the real ones because the column holds one; the full set is on the
        // child rows. Which DAY the payment belongs to is a different question
        // entirely and is answered by `paid_on` — see
        // `ProviderBillingPaymentDayTest`.
        $this->assertSame('2026-04-09', $entry->due_date->toDateString());
        $this->assertSame(['2026-04-09', '2026-05-09'],
            $entry->invoices->map(fn ($i): string => $i->invoice_due_at->toDateString())->all());
    }

    /** Two invoices sharing a due date is not the ambiguous case. */
    public function test_two_invoices_on_one_date_count_as_one_date(): void
    {
        $this->capture([
            'amount_usd' => '190',
            'due_date' => '2026-09-09',
            'provider_payment' => $this->payment(['INV-SYNTH-A', 'INV-SYNTH-B'], '190'),
            'provider_invoices' => [
                $this->invoice('INV-SYNTH-A', '2026-09-09', '95'),
                $this->invoice('INV-SYNTH-B', '2026-09-09', '95'),
            ],
        ])->assertStatus(201);

        $entry = ProviderBillingEntry::query()->sole();
        $this->assertCount(2, $entry->invoices);
        $this->assertSame('2026-09-09', $entry->due_date->toDateString(),
            'both invoices share a date, so there is nothing to choose between');
    }

    // ---- the states ---------------------------------------------------------

    public function test_a_capture_with_no_provider_payment_records_the_money_as_legacy_free(): void
    {
        $this->capture([])->assertStatus(201);

        $entry = ProviderBillingEntry::query()->sole();

        $this->assertSame(ProviderBillingEntry::ATTRIBUTION_UNAVAILABLE, $entry->invoice_attribution_state);
        $this->assertSame('115.00', $entry->amount_usd, 'the payment is recorded regardless');
        $this->assertCount(0, $entry->invoices);
        // Nothing to correct it with, so the client's date stands.
        $this->assertSame('2026-09-09', $entry->due_date->toDateString());
    }

    public function test_a_captured_payment_whose_invoices_have_not_appeared_is_pending(): void
    {
        $this->capture([
            'provider_payment' => $this->payment([]),
        ])->assertStatus(201);

        $entry = ProviderBillingEntry::query()->sole();

        $this->assertSame(ProviderBillingEntry::ATTRIBUTION_PENDING, $entry->invoice_attribution_state);
        $this->assertSame('115.00', $entry->amount_usd);
    }

    /**
     * The trust boundary, over HTTP.
     *
     * A submission naming an invoice the payment does not claim is refused —
     * the money is still recorded, and the row is flagged for a person.
     */
    public function test_an_invoice_the_payment_does_not_claim_is_recorded_as_conflict(): void
    {
        $this->capture([
            'provider_payment' => $this->payment(['INV-SYNTH-SEP-1']),
            'provider_invoices' => [$this->invoice('INV-SYNTH-SMUGGLED', '2026-04-09')],
        ])->assertStatus(201);

        $entry = ProviderBillingEntry::query()->sole();

        $this->assertSame(ProviderBillingEntry::ATTRIBUTION_CONFLICT, $entry->invoice_attribution_state);
        $this->assertCount(0, $entry->invoices, 'a conflict attaches nothing');
        $this->assertSame('115.00', $entry->amount_usd, 'and never loses the payment');
        $this->assertSame('2026-09-09', $entry->due_date->toDateString(),
            'a conflicted attribution may not move the date either');
    }

    public function test_an_invoice_for_another_acc_is_recorded_as_conflict(): void
    {
        $this->capture([
            'provider_payment' => $this->payment(['INV-SYNTH-SEP-1']),
            'provider_invoices' => [
                // array_merge, not `+`: the union operator keeps the LEFT
                // operand's value for a duplicate key, so `+` would have left
                // the ACC unchanged and the test would have proved nothing.
                array_merge($this->invoice('INV-SYNTH-SEP-1', '2026-09-09'),
                    ['accountNumber' => 'ACC-DF-99999999-90009-91']),
            ],
        ])->assertStatus(201);

        $this->assertSame(ProviderBillingEntry::ATTRIBUTION_CONFLICT,
            ProviderBillingEntry::query()->sole()->invoice_attribution_state);
    }

    /** A client may not assert the conclusion; only supply the evidence. */
    public function test_a_client_supplied_attribution_state_is_refused(): void
    {
        foreach (['invoice_attribution_state', 'invoice_attribution_note'] as $key) {
            $this->capture([$key => 'attributed'])
                ->assertStatus(422)
                ->assertJsonPath('code', 'validation_error');
        }
    }

    // ---- replay -------------------------------------------------------------

    /**
     * A retry returns the original and does not attach the invoices twice.
     *
     * The unique index would refuse the second write; this asserts the replay
     * never reaches it, because a 500 on a network retry is a supplier who
     * cannot tell whether their payment was recorded.
     */
    public function test_a_replayed_submission_does_not_duplicate_invoices(): void
    {
        $uuid = (string) Str::uuid();
        $body = [
            'submission_uuid' => $uuid,
            'provider_payment' => $this->payment(['INV-SYNTH-SEP-1']),
            'provider_invoices' => [$this->invoice('INV-SYNTH-SEP-1', '2026-09-09')],
        ];

        $this->capture($body)->assertStatus(201);
        $this->capture($body)->assertStatus(200);

        $entry = ProviderBillingEntry::query()->sole();
        $this->assertCount(1, $entry->invoices);
    }

    // ---- what the ledger reads ----------------------------------------------

    /**
     * The three invoice periods, relative to the month the cost was recorded in.
     *
     * Neutral words for neutral facts. An April invoice settled in September is
     * `previous` — not "overdue", and not a vague word like «تجاوز», because we
     * know the exact date and a judgement is not needed where a date will do.
     */
    public function test_the_ledger_labels_each_invoice_period(): void
    {
        $this->travelTo('2026-09-09 12:48:00');

        foreach ([
            ['2026-04-09', 'previous'],
            ['2026-09-20', 'current'],
            ['2026-10-09', 'later'],
        ] as [$due, $expected]) {
            ProviderBillingEntry::query()->delete();
            $number = 'INV-SYNTH-'.str_replace('-', '', $due);

            $this->capture([
                'provider_payment' => $this->payment([$number]),
                'provider_invoices' => [$this->invoice($number, $due)],
            ])->assertStatus(201);

            $row = $this->ledgerRow();

            $this->assertSame('attributed', $row['invoice_attribution']);
            $this->assertSame($due, $row['invoices'][0]['due_date']);
            $this->assertSame($expected, $row['invoices'][0]['period'], "invoice due {$due}");
        }
    }

    public function test_the_ledger_carries_every_invoice_of_a_multi_invoice_payment(): void
    {
        $this->travelTo('2026-09-09 12:48:00');

        $this->capture([
            'amount_usd' => '190',
            'provider_payment' => $this->payment(['INV-SYNTH-APR-1', 'INV-SYNTH-MAY-1'], '190'),
            'provider_invoices' => [
                $this->invoice('INV-SYNTH-APR-1', '2026-04-09', '95'),
                $this->invoice('INV-SYNTH-MAY-1', '2026-05-09', '95'),
            ],
        ])->assertStatus(201);

        $row = $this->ledgerRow();

        $this->assertSame(2, $row['invoice_count']);
        $this->assertTrue($row['has_multiple_invoice_dates']);
        $this->assertSame(['2026-04-09', '2026-05-09'], array_column($row['invoices'], 'due_date'));
        $this->assertSame(['previous', 'previous'], array_column($row['invoices'], 'period'));
        // The amount stays the payment's, once.
        $this->assertSame('190.00', $row['amount_usd']);
    }

    /** A row captured before any of this says `legacy`, and claims no invoice. */
    public function test_a_legacy_row_reads_as_legacy(): void
    {
        $entry = new ProviderBillingEntry;
        foreach ([
            'public_id' => (string) Str::ulid(), 'submission_uuid' => (string) Str::uuid(),
            'acc_snapshot' => self::ACC, 'billing_account' => self::MAILBOX,
            'amount_usd' => '115.00', 'billing_month' => '2026-09',
            'due_date' => '2026-10-09', 'match_state' => ProviderBillingEntry::UNMATCHED,
            'recorded_by_user_id' => $this->supplier->id, 'recorded_at' => now(),
        ] as $key => $value) {
            $entry->{$key} = $value;
        }
        $entry->save();

        $row = $this->ledgerRow();

        $this->assertSame('legacy', $row['invoice_attribution']);
        $this->assertSame([], $row['invoices']);
        $this->assertSame(0, $row['invoice_count']);
        // Its stored date is preserved COMPLETE — wrong month and all. It is
        // not repaired and not hidden; a person decides what to do with it.
        $this->assertSame('2026-10-09', $row['due_date']);
    }

    /*
     * The day-card assertions moved to `ProviderBillingPaymentDayTest`.
     *
     * They asserted that a day card followed the INVOICE due date and that a
     * payment covering several invoice dates needed a bucket of its own. Both
     * were replaced by the owner's correction: the supplier sends one invoice
     * per day listing what they actually paid that day, so the card follows the
     * PROVIDER PAYMENT date — of which one payment has exactly one, which is
     * what removed the need for the bucket.
     *
     * What this file still owns is the attribution itself: which invoice a
     * payment settled, and what happens when the evidence disagrees.
     */

    // ---- the export ---------------------------------------------------------

    /**
     * The file finance reconciles against carries the invoice, and stays one
     * row per payment.
     */
    public function test_the_export_carries_the_invoice_without_duplicating_the_payment(): void
    {
        $this->travelTo('2026-09-09 12:48:00');

        $this->capture([
            'amount_usd' => '190',
            'provider_payment' => $this->payment(['INV-SYNTH-APR-1', 'INV-SYNTH-MAY-1'], '190'),
            'provider_invoices' => [
                $this->invoice('INV-SYNTH-APR-1', '2026-04-09', '95'),
                $this->invoice('INV-SYNTH-MAY-1', '2026-05-09', '95'),
            ],
        ])->assertStatus(201);

        $rows = $this->exportRows();
        $header = $rows[0];

        $this->assertCount(2, $rows, 'one payment is one row, however many invoices it settled');

        /*
         * The joined invoice cells used to be asserted here. They left the file
         * with the rest of the technical evidence when it was trimmed to the
         * manager's eleven.
         *
         * The property this test is named for is untouched and is the important
         * one: ONE payment is ONE row however many invoices it settled. A
         * $190 payment covering April and May must never export as two $190
         * rows, which would double the supplier cost of every reconciliation
         * done from this file. That is the `assertCount(2, $rows)` above —
         * header plus a single data row — and the amount assertion below.
         *
         * The attribution itself is asserted through the ledger, where it lives.
         */
        $this->assertNotContains('أرقام الفواتير', $header);

        $ledger = $this->ledgerRow();
        $this->assertSame(ProviderBillingEntry::ATTRIBUTION_ATTRIBUTED, $ledger['invoice_attribution']);
        $this->assertSame(
            ['INV-SYNTH-APR-1', 'INV-SYNTH-MAY-1'],
            array_column($ledger['invoices'], 'number'),
        );

        /*
         * `فترات الفواتير` used to be asserted here as
         * `فاتورة سابقة | فاتورة سابقة`, and the column is gone.
         *
         * The previous/current/later classification described an invoice date's
         * relationship to the month the row was filed in. Under the
         * register-then-pay workflow that month is the month of REGISTRATION,
         * so the label said "previous" about every ordinary payment and "later"
         * about a perfectly normal one — and a future invoice cannot be paid, so
         * the distinction had no business meaning to begin with.
         *
         * The invoice NUMBERS and DATES above are untouched: they are evidence,
         * and this only removes a verdict that was being read as one.
         */
        $this->assertNotContains('فترات الفواتير', $header);

        // The money column is untouched by the fan-out.
        $amount = (int) array_search('المبلغ بالدولار', $header, true);
        $this->assertSame('190.00', $rows[1][$amount]);
    }

    /**
     * The columns that were already contractual do not move.
     *
     * Invoice columns are APPENDED, exactly as الرقم was. A consumer reading
     * this file by position must not silently start reading a different column.
     */
    /**
     * The export's column contract, restated for the manager's template.
     *
     * This asserted the OLD order — ACC / المبلغ / استحقاق / حساب الفوترة /
     * نوع العملية, with الرقم appended at index 11. Updated rather than
     * deleted: the reasoning is unchanged (this file is read by position, so a
     * reordering must fail here) and only the contract moved.
     *
     * The manager supplied an eleven-column template, so الرقم is now a leading
     * column rather than an appended one, and `مصدر الرقم` left the file
     * entirely along with every other technical column. Three headings also
     * changed meaning — see `ProviderBillingManagerColumnsTest`.
     */
    public function test_the_established_export_columns_do_not_move(): void
    {
        $this->capture([])->assertStatus(201);

        $header = $this->exportRows()[0];

        $this->assertSame(
            ['ACC', 'رمز الأمين', 'المبلغ بالدولار', 'تاريخ الاستحقاق', 'حساب الفوترة'],
            array_slice($header, 0, 5),
            'the manager template leads the file and is not reorderable',
        );
        $this->assertSame('نوع العملية', $header[5]);
        $this->assertSame('شهر الفوترة', $header[6]);
        $this->assertSame('الرقم', $header[7], 'the account number is now a manager column');
        $this->assertSame('تاريخ دفع المورد', $header[8]);
        $this->assertSame('ملاحظات', $header[9], 'the supplier note keeps a manager column');
        $this->assertSame('سجله', $header[10]);
        // `مصدر الرقم` is no longer in the file at all. It is a LEVANT
        // diagnostic — "this number came from a login rather than a record" —
        // and the manager's template has eleven columns. Still resolved, still
        // on the ledger and in the API.
        $this->assertNotContains('مصدر الرقم', $header);
        $this->assertCount(11, $header, 'the file grew past the manager template');
    }

    /** A legacy row exports its state honestly and claims no invoice. */
    public function test_a_legacy_row_exports_as_unlinked(): void
    {
        $this->capture([])->assertStatus(201);

        /*
         * This asserted the XLSX columns `حالة ربط الفاتورة` and
         * `أرقام الفواتير`. Both left the file when it was trimmed to the
         * manager's eleven — invoice attribution is LEVANT evidence and a
         * person reconciling a supplier invoice has no use for it.
         *
         * The fact it protected has not moved: a legacy row claims no invoice
         * and says so honestly. It is asserted where that now lives — the
         * ledger payload the website reads.
         */
        $this->assertNotContains('حالة ربط الفاتورة', $this->exportRows()[0]);

        $row = $this->ledgerRow();

        // `unavailable`, which is what `غير متوفرة` in the old column meant.
        $this->assertSame(ProviderBillingEntry::ATTRIBUTION_UNAVAILABLE, $row['invoice_attribution']);
        $this->assertSame([], $row['invoices']);
    }

    /** Every exported cell goes through the formula guard. */
    public function test_the_exported_cells_are_written_through_the_formula_guard(): void
    {
        $this->capture([
            // The formula now goes where a person can actually type one. It
            // used to be planted in an invoice number, and that column left the
            // file with the rest of the technical evidence.
            'supplier_note' => '=cmd|calc',
        ])->assertStatus(201);

        /*
         * This defused `أرقام الفواتير`, which is no longer exported.
         *
         * The guarantee it proved is unchanged and still needs proving, so it
         * is repointed at a column that DID survive: `ملاحظات` is the one cell
         * a supplier types freely, which makes it the likeliest formula to
         * reach a spreadsheet. Every cell in this file goes through
         * `SpreadsheetSafeCell`, and the neutralisation is by TYPE — the text
         * is kept byte-for-byte and marked as a string, so asserting the
         * characters alone would prove nothing.
         */
        $sheet = $this->exportSheet();
        $header = $sheet->toArray(null, true, false, false)[0];
        $column = (int) array_search('ملاحظات', $header, true) + 1;
        $cell = $sheet->getCell([$column, 2]);

        $this->assertNotSame(DataType::TYPE_FORMULA, $cell->getDataType());
        $this->assertSame(DataType::TYPE_STRING, $cell->getDataType());
        $this->assertSame('=cmd|calc', $cell->getValue(), 'kept exactly, only defused');
    }

    // ---- correction, deletion and evidence are untouched --------------------

    /**
     * An amount correction restates money. It says nothing about which invoice
     * was paid, so it may not disturb the attribution.
     */
    public function test_a_correction_leaves_the_invoice_attribution_alone(): void
    {
        $this->capture([
            'provider_payment' => $this->payment(['INV-SYNTH-SEP-1']),
            'provider_invoices' => [$this->invoice('INV-SYNTH-SEP-1', '2026-09-09')],
        ])->assertStatus(201);

        $entry = ProviderBillingEntry::query()->sole();
        $this->grantCorrect();
        $this->signInVerified($this->supplier->fresh());

        $this->postJson("/api/accounts/provider-billing/entries/{$entry->public_id}/corrections", [
            'amount_usd' => '90',
            'reason' => 'أعيد احتسابه',
        ])->assertOk();

        $entry->refresh();

        $this->assertSame('90.00', $entry->amount_usd, 'the amount changed...');
        $this->assertSame($entry->id, ProviderBillingEntry::query()->sole()->id, '...on the same row');
        $this->assertSame(ProviderBillingEntry::ATTRIBUTION_ATTRIBUTED, $entry->invoice_attribution_state);
        $this->assertCount(1, $entry->invoices, 'and the invoice is exactly as the provider stated it');
        $this->assertSame('2026-09-09', $entry->due_date->toDateString());
    }

    /**
     * A deleted payment takes its invoices out of every read with it, and
     * leaves no orphan.
     *
     * Deletion here is logical, so the child rows survive in the table — they
     * are part of the record being kept, not decoration. What matters is that
     * nothing reads them any more, which follows from the parent leaving
     * `current()`.
     */
    public function test_deleting_a_payment_removes_its_invoices_from_every_read(): void
    {
        $this->capture([
            'provider_payment' => $this->payment(['INV-SYNTH-SEP-1']),
            'provider_invoices' => [$this->invoice('INV-SYNTH-SEP-1', '2026-09-09')],
        ])->assertStatus(201);

        $entry = ProviderBillingEntry::query()->sole();
        $this->grantCorrect();
        $this->signInVerified($this->supplier->fresh());

        $this->deleteJson("/api/accounts/provider-billing/entries/{$entry->public_id}", [
            'reason' => 'سُجّلت بالخطأ',
        ])->assertOk();

        $this->assertSame([], $this->ledgerRows(), 'the payment is gone from the ledger');
        $this->assertSame(1, ProviderBillingEntryInvoice::query()->count(),
            'the snapshot is kept with the audited record, not shredded');
        $this->assertNotNull($entry->fresh()->deleted_at);
    }

    /**
     * The day list and the day detail agree.
     *
     * They are one dimension deliberately: a list that offers no card for a
     * date while the detail for that date shows money is a reconciliation that
     * cannot be checked.
     *
     * This used to assert the multi-invoice EXCLUSION — a payment covering two
     * invoice dates was kept out of both single-date buckets. That exclusion is
     * gone, because grouping moved to the provider's payment date and one
     * payment has exactly one of those. The property it was protecting is what
     * survives: whatever the day list says a date holds, the detail for that
     * date holds the same.
     */
    public function test_the_day_list_and_the_day_detail_agree(): void
    {
        $this->travelTo('2026-09-09 12:48:00');

        $this->capture([
            'amount_usd' => '190',
            'provider_payment' => $this->payment(['INV-SYNTH-APR-3', 'INV-SYNTH-MAY-3'], '190'),
            'provider_invoices' => [
                $this->invoice('INV-SYNTH-APR-3', '2026-04-09', '95'),
                $this->invoice('INV-SYNTH-MAY-3', '2026-05-09', '95'),
            ],
        ])->assertStatus(201);

        $days = $this->summary()['days'];

        $this->assertSame(['2026-09-09'], array_column($days, 'date'),
            'a payment covering April and May was still MADE on one day');
        $this->assertSame('190.00', $days[0]['total_usd']);

        $detail = $this->getJson('/api/accounts/provider-billing/daily?date=2026-09-09')
            ->assertOk()->json();

        $this->assertSame(1, $detail['entry_count']);
        $this->assertSame('190.00', $detail['grand_total_usd'], 'counted once, in full');

        // Neither invoice date carries the money.
        foreach (['2026-04-09', '2026-05-09'] as $invoiceDate) {
            $this->assertSame('0.00',
                $this->getJson('/api/accounts/provider-billing/daily?date='.$invoiceDate)
                    ->assertOk()->json('grand_total_usd'),
                "{$invoiceDate} is when an invoice was due, not when it was paid");
        }
    }

    /**
     * Invoices never travel with a row the caller could not see.
     *
     * The attribution is read by entry id, from the page the ledger already
     * scoped — so this asserts the property rather than the mechanism: another
     * supplier's payment is absent, and so is its invoice.
     */
    public function test_invoices_are_never_read_for_a_row_outside_scope(): void
    {
        $this->travelTo('2026-09-09 12:48:00');

        $this->capture([
            'provider_payment' => $this->payment(['INV-SYNTH-MINE']),
            'provider_invoices' => [$this->invoice('INV-SYNTH-MINE', '2026-09-09')],
        ])->assertStatus(201);

        // A payment on a mailbox this supplier holds no assignment for.
        $foreign = new ProviderBillingEntry;
        foreach ([
            'public_id' => (string) Str::ulid(), 'submission_uuid' => (string) Str::uuid(),
            'acc_snapshot' => self::OTHER_ACC, 'billing_account' => 'bg.19',
            'amount_usd' => '500.00', 'billing_month' => '2026-09',
            'due_date' => '2026-09-19', 'match_state' => ProviderBillingEntry::UNMATCHED,
            'invoice_attribution_state' => ProviderBillingEntry::ATTRIBUTION_ATTRIBUTED,
            'recorded_by_user_id' => null, 'recorded_at' => now(),
        ] as $key => $value) {
            $foreign->{$key} = $value;
        }
        $foreign->save();

        $invoice = new ProviderBillingEntryInvoice;
        $invoice->provider_billing_entry_id = $foreign->id;
        $invoice->invoice_number = 'INV-SYNTH-THEIRS';
        $invoice->invoice_due_at = '2026-09-19';
        $invoice->save();

        // The supplier holds `provider-billing.capture` plus one assignment, so
        // their scope is their own mailbox and their own direct captures.
        $this->signInFreshSupplier();
        $rows = $this->getJson('/api/accounts/provider-billing/entries?month=2026-09')
            ->assertOk()->json('data');

        $numbers = [];
        foreach ($rows as $row) {
            foreach ($row['invoices'] as $each) {
                $numbers[] = $each['number'];
            }
        }

        $this->assertSame(['INV-SYNTH-MINE'], $numbers,
            'a foreign payment\'s invoice must not appear');
        $this->assertNotContains('500.00', array_column($rows, 'amount_usd'));
    }

    // ---- the diagnostic note -------------------------------------------------

    /**
     * The extension says WHY, and the server keeps it — from an allow-list.
     *
     * Every extension-side failure used to collapse into one server string
     * (`no provider payment reference`), because the server received nothing
     * either way and could not tell "the payment has not propagated" from "the
     * payment was not on the page we read". That blind spot is what made the
     * production defect invisible.
     */
    public function test_a_recognised_client_note_is_kept(): void
    {
        $this->capture(['provider_attribution_note' => 'current_payment_not_captured'])
            ->assertStatus(201);

        $entry = ProviderBillingEntry::query()->sole();

        $this->assertSame(ProviderBillingEntry::ATTRIBUTION_UNAVAILABLE, $entry->invoice_attribution_state);
        $this->assertSame('current_payment_not_captured', $entry->invoice_attribution_note);
    }

    /**
     * An unrecognised note is DROPPED, not stored.
     *
     * It is the only value a browser extension contributes to this row, and it
     * is read back by finance. Storing whatever arrived would make it a
     * free-text channel rather than a diagnostic.
     */
    public function test_an_unrecognised_client_note_is_dropped(): void
    {
        foreach ([
            'anything at all',
            '<script>alert(1)</script>',
            'attributed',
            'ATTRIBUTED',
            '',
        ] as $bogus) {
            ProviderBillingEntry::query()->delete();

            $this->capture([
                'submission_uuid' => (string) Str::uuid(),
                'provider_attribution_note' => $bogus,
            ])->assertStatus(201);

            $entry = ProviderBillingEntry::query()->sole();

            $this->assertSame(ProviderBillingEntry::ATTRIBUTION_UNAVAILABLE, $entry->invoice_attribution_state);
            $this->assertSame('no provider payment reference', $entry->invoice_attribution_note,
                "the bogus note '{$bogus}' reached the column");
        }
    }

    /**
     * A note can never change the STATE.
     *
     * The reported reason travels beside the evidence; it is not evidence. A
     * client claiming `applied_invoices_still_empty` on a capture that resolved
     * perfectly well must still be `attributed`.
     */
    public function test_a_client_note_cannot_change_the_derived_state(): void
    {
        $this->capture([
            'provider_payment' => $this->payment(['INV-SYNTH-SEP-1']),
            'provider_invoices' => [$this->invoice('INV-SYNTH-SEP-1', '2026-09-09')],
            'provider_attribution_note' => 'current_payment_stale',
        ])->assertStatus(201);

        $entry = ProviderBillingEntry::query()->sole();

        $this->assertSame(ProviderBillingEntry::ATTRIBUTION_ATTRIBUTED, $entry->invoice_attribution_state);
        $this->assertCount(1, $entry->invoices);
        // The resolver's own note wins for a resolved row: the reported reason
        // described a failure that did not happen.
        $this->assertNotSame('current_payment_stale', $entry->invoice_attribution_note);
    }

    /** And it reaches the table, so an operator never opens the database for it. */
    public function test_the_reason_reaches_the_ledger_payload(): void
    {
        $this->capture(['provider_attribution_note' => 'applied_invoices_still_empty'])
            ->assertStatus(201);

        $row = $this->ledgerRow();

        $this->assertSame('unavailable', $row['invoice_attribution']);
        $this->assertSame('applied_invoices_still_empty', $row['invoice_attribution_note']);
    }

    // ---- every operation type gets attribution -------------------------------

    /**
     * @return list<array{0:string|null}>
     *
     * `billing_account` is included deliberately. The Billing Account guard in
     * `ProviderBillingAccountNumberResolver` governs deriving an ACCOUNT NUMBER
     * from a login email and has nothing to do with invoice attribution — a
     * mailbox payment settles a real invoice like any other.
     */
    public static function everyOperation(): array
    {
        return [
            'billing account' => [ProviderBillingEntry::OPERATION_BILLING_ACCOUNT],
            'new activation' => [ProviderBillingEntry::OPERATION_NEW_ACTIVATION],
            'transfer or renewal' => [ProviderBillingEntry::OPERATION_TRANSFER_OR_RENEWAL],
        ];
    }

    #[DataProvider('everyOperation')]
    public function test_invoice_attribution_runs_for_every_operation_type(string $operation): void
    {
        $direct = in_array($operation, ProviderBillingEntry::DIRECT_OPERATIONS, true);

        if ($direct) {
            // A direct operation needs the DIRECT login and its own permission:
            // the mailbox path assigns `billing_account` itself and refuses a
            // claimed operation. Both routes are exercised here on purpose —
            // that the two paths differ in AUTHORISATION is exactly why it is
            // worth proving they do not differ in ATTRIBUTION.
            app(PlatformPermissionService::class)->bootstrapGrant(
                $this->supplier->fresh(),
                PlatformPermissionService::PROVIDER_BILLING_DIRECT_CAPTURE,
                new GrantExplicitPermissionCommand,
            );
        }

        $this->capture(array_filter([
            'provider_billing_email' => $direct ? 'shamstar.site@example.test' : null,
            'operation_type' => $direct ? $operation : null,
            'provider_payment' => $this->payment(['INV-SYNTH-SEP-1']),
            'provider_invoices' => [$this->invoice('INV-SYNTH-SEP-1', '2026-09-09')],
        ]))->assertStatus(201);

        $entry = ProviderBillingEntry::query()->sole();

        $this->assertSame(ProviderBillingEntry::ATTRIBUTION_ATTRIBUTED, $entry->invoice_attribution_state,
            "{$operation} did not get invoice attribution");
        $this->assertSame('INV-SYNTH-SEP-1', $entry->invoices()->sole()->invoice_number);
    }

    // ---- helpers ------------------------------------------------------------

    /** A verified session for the supplier, WITHOUT the estate-wide view grant. */
    private function signInFreshSupplier(): void
    {
        $this->signInVerified($this->supplier->fresh());
    }

    /** @return list<list<string|null>> */
    private function exportRows(): array
    {
        return $this->exportSheet()->toArray(null, true, false, false);
    }

    private function exportSheet(): Worksheet
    {
        $this->grantView();
        $this->signInVerified($this->supplier->fresh());

        $response = $this->get('/api/accounts/provider-billing/export?month=2026-09');
        $response->assertOk();

        $path = tempnam(sys_get_temp_dir(), 'pbia').'.xlsx';
        file_put_contents($path, $response->streamedContent());
        $sheet = IOFactory::load($path)->getActiveSheet();
        @unlink($path);

        return $sheet;
    }

    /** @return list<array<string,mixed>> */
    private function ledgerRows(): array
    {
        $this->grantView();
        $this->signInVerified($this->supplier->fresh());

        return $this->getJson('/api/accounts/provider-billing/entries?month=2026-09')
            ->assertOk()->json('data');
    }

    private function grantCorrect(): void
    {
        foreach ([
            PlatformPermissionService::PROVIDER_BILLING_VIEW,
            PlatformPermissionService::PROVIDER_BILLING_CORRECT,
            PlatformPermissionService::PROVIDER_BILLING_DELETE,
        ] as $permission) {
            app(PlatformPermissionService::class)->bootstrapGrant(
                $this->supplier->fresh(), $permission, new GrantExplicitPermissionCommand,
            );
        }
    }

    /** @return array<string,mixed> */
    private function ledgerRow(): array
    {
        $this->grantView();
        $this->signInVerified($this->supplier->fresh());

        return $this->getJson('/api/accounts/provider-billing/entries?month=2026-09')
            ->assertOk()->json('data')[0];
    }

    /** @return array<string,mixed> */
    private function summary(): array
    {
        $this->grantView();
        $this->signInVerified($this->supplier->fresh());

        return $this->getJson('/api/accounts/provider-billing/summary?month=2026-09')
            ->assertOk()->json();
    }

    private function grantView(): void
    {
        app(PlatformPermissionService::class)->bootstrapGrant(
            $this->supplier->fresh(),
            PlatformPermissionService::PROVIDER_BILLING_VIEW,
            new GrantExplicitPermissionCommand,
        );
    }

    /** @param array<string,mixed> $overrides */
    private function capture(array $overrides)
    {
        return $this->withToken($this->token)->postJson(self::CAPTURE, array_merge([
            'submission_uuid' => (string) Str::uuid(),
            'acc' => self::ACC,
            'provider_billing_email' => self::LOGIN,
            'amount_usd' => '115',
            'due_date' => '2026-09-09',
        ], $overrides));
    }

    /**
     * @param  list<string>  $applied
     * @return array<string,mixed>
     */
    private function payment(array $applied, string $amount = '115'): array
    {
        return [
            'publicId' => self::PAY,
            'status' => 'Captured',
            'amount' => $amount,
            'currencyCode' => 'EUR',
            'paymentDate' => '2026-09-09T12:48:16.534925',
            'appliedInvoiceNumbers' => $applied,
        ];
    }

    /** @return array<string,mixed> */
    private function invoice(string $number, string $due, string $total = '115'): array
    {
        return [
            'payableEntityReferenceId' => $number,
            'accountNumber' => self::ACC,
            'paymentDueDate' => $due.'T02:24:21.838679+00:00',
            'payableEntityCreatedDate' => $due.'T02:24:21.988951+00:00',
            'totalAmount' => $total,
            'isoCurrencyCode' => 'EUR',
            'payableEntityType' => 5,
            'payableEntityStatus' => 2,
        ];
    }
}
