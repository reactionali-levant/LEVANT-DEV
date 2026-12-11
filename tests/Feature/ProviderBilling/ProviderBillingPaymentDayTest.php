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
use PhpOffice\PhpSpreadsheet\IOFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Concerns\EnrolsTwoFactor;
use Tests\TestCase;

/**
 * The day a supplier payment belongs to is the day the SUPPLIER PAID.
 *
 * ## The correction
 *
 * The supplier sends LEVANT one invoice per day listing what they actually paid
 * that day. So the reconciliation unit is the provider's own `paymentDate`, and
 * two other dates that look like candidates are not:
 *
 *  - **the invoice due date** may be days or months earlier. An April invoice
 *    settled on 9 September is on the 9 September supplier invoice, and putting
 *    it on an April card would leave that day's total unmatchable.
 *  - **`recorded_at`** is when an employee typed it in. A payment registered the
 *    next morning did not move to the next day.
 *
 * ## What this actually changed
 *
 * Less than it looks. `paid_on` was added by the 2026-09-08 refile migration
 * *for* this — "the payment DAY, stored beside its month", with its own index —
 * and the breakdown was never switched over to it, so it still grouped by
 * `due_date`. The fixture in `ProviderBillingDailyBreakdownTest` set both
 * columns to the same value, so nothing could tell.
 *
 * `paid_on` now means the day the provider took the payment whenever a verified
 * `Captured` payment says so, and falls back to the capture day when nothing
 * does. `billing_month` stays `Y-m` of it, which was already the invariant.
 */
final class ProviderBillingPaymentDayTest extends TestCase
{
    use EnrolsTwoFactor;
    use RefreshDatabase;

    private const CAPTURE = '/api/starlink/provider-billing/entries';

    private const MAILBOX = 'bg.9';

    private const LOGIN = 'bg-9@example.test';

    private const ACC = 'ACC-DF-10000001-20002-31';

    private User $supplier;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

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
            // A year, not a day: several tests travel weeks forward to reach the
            // month boundary this feature is about, and a token that expired
            // under them would answer 401 and look like an authorization bug.
        ], now()->addYear())->plainTextToken;
    }

    // ---- the day is the day the provider took the money ---------------------

    /**
     * @return list<array{0:string,1:string}>
     *
     * Every one of these was paid on 9 September. The invoice due date varies
     * from a week earlier to five months earlier, and none of it moves the day.
     */
    public static function invoicesPaidOnTheNinth(): array
    {
        return [
            'due a week before' => ['2026-09-02', 'current'],
            'due two days before' => ['2026-09-07', 'current'],
            'due five months before' => ['2026-04-01', 'previous'],
            'due the same day' => ['2026-09-09', 'current'],
        ];
    }

    #[DataProvider('invoicesPaidOnTheNinth')]
    public function test_the_daily_card_follows_the_provider_payment_date(string $due, string $period): void
    {
        $this->travelTo('2026-09-09 18:00:00');

        $this->capture([
            'due_date' => $due,
            'provider_payment' => $this->payment(['INV-SYNTH-1'], paidAt: '2026-09-09T12:48:16.534925'),
            'provider_invoices' => [$this->invoice('INV-SYNTH-1', $due)],
        ])->assertStatus(201);

        $summary = $this->summary('2026-09');

        $this->assertSame(['2026-09-09'], array_column($summary['days'], 'date'),
            "an invoice due {$due} paid on 9 September belongs to 9 September");
        $this->assertSame('115.00', $summary['days'][0]['total_usd']);

        // ...and the invoice keeps its own date and its own label.
        $row = $this->ledgerRow();
        $this->assertSame($due, $row['invoices'][0]['due_date']);
        $this->assertSame($period, $row['invoices'][0]['period']);
    }

    /** The invoice's own date is still exact, and still shown. */
    public function test_the_invoice_due_date_remains_available_and_exact(): void
    {
        $this->travelTo('2026-09-09 18:00:00');

        $this->capture([
            'due_date' => '2026-04-01',
            'provider_payment' => $this->payment(['INV-SYNTH-APR'], paidAt: '2026-09-09T12:48:16.534925'),
            'provider_invoices' => [$this->invoice('INV-SYNTH-APR', '2026-04-01')],
        ])->assertStatus(201);

        $entry = ProviderBillingEntry::query()->sole();

        $this->assertSame('2026-04-01', $entry->due_date->toDateString(), 'the invoice date');
        $this->assertSame('2026-04-01', $entry->invoices()->sole()->invoice_due_at->toDateString());
        $this->assertSame('2026-09-09', $entry->paid_on->toDateString(), 'the day it was paid');
        $this->assertSame('2026-09-09 12:48:16', $entry->provider_paid_at->toDateTimeString());
    }

    /**
     * Registering it late does not move it.
     *
     * `recorded_at` is audit metadata. A supplier payment taken at 23:50 and
     * typed into LEVANT the next morning is still on the previous day's
     * supplier invoice, and a day total that shifted with the typist would
     * never match the paper.
     */
    public function test_recording_the_next_day_does_not_move_the_payment(): void
    {
        // Paid on the 9th; recorded on the 10th. 23:50 on the business
        // calendar (Europe/Istanbul, +03:00), stated with its offset: the same
        // instant written offset-less would be read as UTC — 02:50 on the
        // 10th locally — which is the next day's invoice.
        $this->travelTo('2026-09-10 09:15:00');

        $this->capture([
            'due_date' => '2026-09-09',
            'provider_payment' => $this->payment(['INV-SYNTH-1'], paidAt: '2026-09-09T23:50:00+03:00'),
            'provider_invoices' => [$this->invoice('INV-SYNTH-1', '2026-09-09')],
        ])->assertStatus(201);

        $entry = ProviderBillingEntry::query()->sole();

        $this->assertSame('2026-09-09', $entry->paid_on->toDateString());
        $this->assertSame('2026-09-10', $entry->recorded_at->toDateString(), 'audit metadata, unchanged');
        $this->assertSame(['2026-09-09'], array_column($this->summary('2026-09')['days'], 'date'));
    }

    // ---- the month follows the payment too ----------------------------------

    /**
     * `billing_month` is the month the supplier PAID.
     *
     * It came from the capture instant, which is right whenever the two agree
     * and silently wrong when they do not — a payment taken on 30 September and
     * registered on 1 October landed in October's workspace and left September
     * short by that amount.
     */
    public function test_the_billing_month_follows_the_provider_payment(): void
    {
        $this->travelTo('2026-10-01 09:00:00');

        // 22:10 on 30 September on the business calendar. Offset-less, this
        // test once read as UTC 22:10 — which is 01:10 on 1 October in
        // Europe/Istanbul, and October money. See the boundary tests below.
        $this->capture([
            'due_date' => '2026-09-30',
            'provider_payment' => $this->payment(['INV-SYNTH-1'], paidAt: '2026-09-30T22:10:00+03:00'),
            'provider_invoices' => [$this->invoice('INV-SYNTH-1', '2026-09-30')],
        ])->assertStatus(201);

        $entry = ProviderBillingEntry::query()->sole();

        $this->assertSame('2026-09', $entry->billing_month, 'paid in September, so September money');
        $this->assertSame('2026-09-30', $entry->paid_on->toDateString());
        // The invariant the refile migration established: the month is always
        // the month of the day.
        $this->assertSame($entry->paid_on->format('Y-m'), $entry->billing_month);
    }

    /** With no verified provider payment, the capture instant still decides. */
    public function test_without_a_verified_payment_the_capture_instant_still_decides(): void
    {
        $this->travelTo('2026-10-01 09:00:00');

        $this->capture(['due_date' => '2026-09-30'])->assertStatus(201);

        $entry = ProviderBillingEntry::query()->sole();

        $this->assertSame('2026-10', $entry->billing_month);
        $this->assertSame('2026-10-01', $entry->paid_on->toDateString());
        $this->assertNull($entry->provider_paid_at);
    }

    /**
     * A payment that never succeeded supplies no date either.
     *
     * `unavailable` means the publicId was missing or the status was not
     * `Captured`. Neither is a payment day, and taking `paymentDate` off a
     * Failed charge would file money on the day nothing happened.
     */
    public function test_a_payment_that_is_not_captured_supplies_no_day(): void
    {
        $this->travelTo('2026-10-01 09:00:00');

        $this->capture([
            'due_date' => '2026-09-30',
            'provider_payment' => $this->payment(['INV-SYNTH-1'],
                paidAt: '2026-09-30T22:10:00', status: 'Failed'),
        ])->assertStatus(201);

        $entry = ProviderBillingEntry::query()->sole();

        $this->assertSame('2026-10-01', $entry->paid_on->toDateString());
        $this->assertNull($entry->provider_paid_at);
    }

    /**
     * A payment whose invoices have not appeared yet still knows its own day.
     *
     * `pending` is about the INVOICE link. The payment itself was found by
     * public id and was `Captured`, so its date is as factual as any.
     */
    public function test_a_pending_attribution_still_uses_the_provider_payment_day(): void
    {
        $this->travelTo('2026-09-10 09:00:00');

        $this->capture([
            'due_date' => '2026-09-09',
            'provider_payment' => $this->payment([], paidAt: '2026-09-09T12:48:16'),
        ])->assertStatus(201);

        $entry = ProviderBillingEntry::query()->sole();

        $this->assertSame(ProviderBillingEntry::ATTRIBUTION_PENDING, $entry->invoice_attribution_state);
        $this->assertSame('2026-09-09', $entry->paid_on->toDateString());
        $this->assertSame('2026-09', $entry->billing_month);
    }

    /**
     * The regression boundary for retiring invoice attribution.
     *
     * The extension no longer walks the invoice history, so a capture now
     * arrives with a verified payment and NO `provider_invoices` — permanently,
     * not just while the provider is catching up. Every fact the payment
     * supplies has to survive that, because none of them is an invoice fact:
     * the day the money is filed under, the month that follows it, the
     * provider's own instant, and the payment's identity.
     *
     * The child-row assertion is the other half. Attribution is retired, so a
     * new capture must attach nothing — and if it silently did, the invoice
     * surfaces we removed would quietly refill.
     */
    public function test_a_verified_payment_with_no_invoices_keeps_every_payment_fact(): void
    {
        $this->travelTo('2026-09-10 09:00:00');

        $this->capture([
            'due_date' => '2026-09-09',
            'provider_payment' => $this->payment([], paidAt: '2026-09-09T12:48:16'),
        ])->assertStatus(201);

        $entry = ProviderBillingEntry::query()->sole();

        // The filing day and its month, taken from the payment exactly as before.
        $this->assertSame('2026-09-09', $entry->paid_on->toDateString());
        $this->assertSame('2026-09', $entry->billing_month);

        // Starlink's own instant, and the payment's identity.
        $this->assertSame('11111111-2222-4333-8444-555555555555', $entry->provider_payment_public_id);
        $this->assertNotNull($entry->provider_paid_at);
        $this->assertSame('2026-09-09', $entry->provider_paid_at->toDateString());

        // Nothing was attached, and that is not a defect: the linkage is retired.
        $this->assertSame(0, ProviderBillingEntryInvoice::query()->count());
        $this->assertNotSame(ProviderBillingEntry::ATTRIBUTION_CONFLICT, $entry->invoice_attribution_state);
    }

    // ---- one payment, several invoices, one day -----------------------------

    /**
     * The multi-invoice case stopped being ambiguous.
     *
     * A payment covering April and May had no single INVOICE date, which is why
     * it needed a bucket of its own. It has always had exactly one PAYMENT date,
     * so it now files like everything else — and the special bucket is gone.
     */
    public function test_one_payment_across_two_invoice_dates_counts_once_on_its_payment_day(): void
    {
        $this->travelTo('2026-09-09 18:00:00');

        $this->capture([
            'amount_usd' => '190',
            'due_date' => '2026-04-09',
            'provider_payment' => $this->payment(['INV-SYNTH-APR', 'INV-SYNTH-MAY'],
                amount: '190', paidAt: '2026-09-09T12:48:16'),
            'provider_invoices' => [
                $this->invoice('INV-SYNTH-APR', '2026-04-09', '95'),
                $this->invoice('INV-SYNTH-MAY', '2026-05-09', '95'),
            ],
        ])->assertStatus(201);

        $summary = $this->summary('2026-09');

        $this->assertSame(['2026-09-09'], array_column($summary['days'], 'date'));
        $this->assertSame('190.00', $summary['days'][0]['total_usd'], 'counted once, in full');
        $this->assertSame(1, $summary['days'][0]['entry_count']);
        $this->assertSame('190.00', $summary['total_amount_usd']);

        // The bucket that existed only because grouping used invoice dates.
        $this->assertArrayNotHasKey('multi_invoice', $summary);

        // Both invoices are still there, with their own dates.
        $row = $this->ledgerRow();
        $this->assertSame(['2026-04-09', '2026-05-09'], array_column($row['invoices'], 'due_date'));
        $this->assertSame('190.00', $row['amount_usd']);
    }

    /** A day's detail holds every payment made that day, whatever it settled. */
    public function test_a_days_detail_holds_invoices_from_many_periods(): void
    {
        $this->travelTo('2026-09-09 18:00:00');

        foreach ([['2026-09-02', 'INV-A'], ['2026-09-07', 'INV-B'], ['2026-04-01', 'INV-C']] as $i => [$due, $number]) {
            $this->capture([
                'acc' => sprintf('ACC-DF-%08d-20002-31', 10000001 + $i),
                'due_date' => $due,
                'provider_payment' => array_merge(
                    $this->payment([$number], paidAt: '2026-09-09T12:48:16'),
                    ['publicId' => sprintf('%08d-2222-4333-8444-555555555555', $i)],
                ),
                'provider_invoices' => [array_merge($this->invoice($number, $due),
                    ['accountNumber' => sprintf('ACC-DF-%08d-20002-31', 10000001 + $i)])],
            ])->assertStatus(201);
        }

        $summary = $this->summary('2026-09');

        $this->assertSame(['2026-09-09'], array_column($summary['days'], 'date'));
        $this->assertSame(3, $summary['days'][0]['entry_count']);
        $this->assertSame('345.00', $summary['days'][0]['total_usd']);

        $this->grantView();
        $this->signInVerified($this->supplier->fresh());
        $detail = $this->getJson('/api/accounts/provider-billing/daily?date=2026-09-09')
            ->assertOk()->json();

        $this->assertSame(3, $detail['entry_count']);
        $this->assertSame('345.00', $detail['grand_total_usd']);
    }

    // ---- history is left alone ----------------------------------------------

    /**
     * A row from before any of this keeps its month, its day and its dates.
     *
     * Nothing here can know when the provider took an old payment, and
     * back-filling one from `recorded_at` or a due date would rewrite settled
     * months with a guess.
     */
    public function test_legacy_rows_are_untouched(): void
    {
        $entry = new ProviderBillingEntry;
        foreach ([
            'public_id' => (string) Str::ulid(), 'submission_uuid' => (string) Str::uuid(),
            'acc_snapshot' => self::ACC, 'billing_account' => self::MAILBOX,
            'amount_usd' => '115.00', 'billing_month' => '2026-08',
            'paid_on' => '2026-08-20', 'due_date' => '2026-10-09',
            'match_state' => ProviderBillingEntry::UNMATCHED,
            'recorded_by_user_id' => $this->supplier->id, 'recorded_at' => '2026-08-20 10:00:00',
        ] as $key => $value) {
            $entry->{$key} = $value;
        }
        $entry->save();

        $fresh = $entry->fresh();

        $this->assertSame('2026-08', $fresh->billing_month);
        $this->assertSame('2026-08-20', $fresh->paid_on->toDateString());
        $this->assertSame('2026-10-09', $fresh->due_date->toDateString());
        $this->assertSame(ProviderBillingEntry::ATTRIBUTION_LEGACY, $fresh->invoice_attribution_state);
        $this->assertNull($fresh->provider_paid_at);

        // It groups on the day it already claimed.
        $this->assertSame(['2026-08-20'], array_column($this->summary('2026-08')['days'], 'date'));
    }

    // ---- the export tells the two dates apart -------------------------------

    /**
     * Three dates, three columns, and none of them is the others.
     *
     * This asserted TWO columns: `تاريخ دفع المورد` held the provider's payment
     * day, and the invoice date sat beside it. It is updated rather than
     * deleted because the property it protects — that these dates can and do
     * disagree, and that the file says which is which — is the whole point and
     * is now bigger.
     *
     * What replaced it: the manager defined `تاريخ دفع المورد` as the LEVANT
     * REGISTRATION time. The supplier registers every device first and pays
     * Starlink half an hour later, so the provider's own instant does not exist
     * when the row is written; it is exported separately as
     * `تاريخ الدفع لدى Starlink` when it is ever known.
     */
    public function test_the_export_tells_registration_provider_payment_and_invoice_dates_apart(): void
    {
        $this->travelTo('2026-09-09 18:00:00');

        $this->capture([
            'due_date' => '2026-04-01',
            'provider_payment' => $this->payment(['INV-SYNTH-APR'], paidAt: '2026-09-09T12:48:16'),
            'provider_invoices' => [$this->invoice('INV-SYNTH-APR', '2026-04-01')],
        ])->assertStatus(201);

        $rows = $this->exportRows();
        $header = $rows[0];

        $registered = (int) array_search('تاريخ دفع المورد', $header, true);

        /*
         * When the supplier registered with LEVANT — the manager's column, and
         * now the ONLY date of the three that the file carries.
         *
         * The DAY, not the instant. This asserted `2026-09-09 18:00:00` until
         * the column became date-only: the owner reconciles this file against a
         * supplier invoice carrying a date and no clock, so a time beside every
         * row was noise in the one column somebody reads down. Nothing is lost
         * here — the disagreement this test exists for is asserted below against
         * the ENTRY at full precision, which is where it already lived.
         */
        $this->assertSame('2026-09-09', $rows[1][$registered]);

        /*
         * The other two used to be columns here: `تاريخ الدفع لدى Starlink`
         * (the provider's own instant) and `تواريخ استحقاق الفواتير` (the
         * invoice). Both left when the file was trimmed to the manager's
         * eleven — two more columns with "payment" or "due" in their headings,
         * beside the business ones, is exactly the confusion this whole feature
         * has been untangling.
         *
         * They are still recorded, and the DISAGREEMENT this test exists for is
         * asserted below against the entry itself, which is where it now lives.
         */
        $this->assertNotContains('تاريخ الدفع لدى Starlink', $header);
        $this->assertNotContains('تواريخ استحقاق الفواتير', $header);

        $entry = ProviderBillingEntry::query()->latest('id')->sole();

        $this->assertSame('2026-09-09 18:00:00', $entry->recorded_at?->toDateTimeString());
        $this->assertSame('2026-09-09 12:48:16', $entry->provider_paid_at?->toDateTimeString());
        $this->assertSame('2026-04-01', $entry->invoices()->sole()->invoice_due_at?->toDateString());

        $this->assertNotSame(
            $entry->recorded_at?->toDateTimeString(),
            $entry->provider_paid_at?->toDateTimeString(),
            'the registration time and the provider instant must be able to disagree',
        );

        // The manager's file is exactly its eleven.
        $this->assertSame(
            ['ACC', 'رمز الأمين', 'المبلغ بالدولار', 'تاريخ الاستحقاق', 'حساب الفوترة'],
            array_slice($header, 0, 5),
        );
        $this->assertCount(11, $header);
    }

    // ---- attribution is unchanged -------------------------------------------

    public function test_invoice_attribution_still_refuses_an_unclaimed_invoice(): void
    {
        $this->travelTo('2026-09-09 18:00:00');

        $this->capture([
            'provider_payment' => $this->payment(['INV-SYNTH-1'], paidAt: '2026-09-09T12:48:16'),
            'provider_invoices' => [$this->invoice('INV-SYNTH-SMUGGLED', '2026-04-01')],
        ])->assertStatus(201);

        $entry = ProviderBillingEntry::query()->sole();

        $this->assertSame(ProviderBillingEntry::ATTRIBUTION_CONFLICT, $entry->invoice_attribution_state);
        $this->assertCount(0, $entry->invoices);
        // The payment identity was still verified, so its day is still known.
        $this->assertSame('2026-09-09', $entry->paid_on->toDateString());
    }

    // ---- helpers ------------------------------------------------------------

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
    private function payment(
        array $applied,
        string $amount = '115',
        string $paidAt = '2026-09-09T12:48:16.534925',
        string $status = 'Captured',
    ): array {
        return [
            'publicId' => '11111111-2222-4333-8444-555555555555',
            'status' => $status,
            'amount' => $amount,
            'currencyCode' => 'EUR',
            'paymentDate' => $paidAt,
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
        ];
    }

    /** @return array<string,mixed> */
    private function summary(string $month): array
    {
        $this->grantView();
        $this->signInVerified($this->supplier->fresh());

        return $this->getJson('/api/accounts/provider-billing/summary?month='.$month)
            ->assertOk()->json();
    }

    /** @return array<string,mixed> */
    private function ledgerRow(): array
    {
        $this->grantView();
        $this->signInVerified($this->supplier->fresh());

        return $this->getJson('/api/accounts/provider-billing/entries?month=2026-09')
            ->assertOk()->json('data')[0];
    }

    /** @return list<list<string|null>> */
    private function exportRows(): array
    {
        $this->grantView();
        $this->signInVerified($this->supplier->fresh());

        $response = $this->get('/api/accounts/provider-billing/export?month=2026-09');
        $response->assertOk();

        $path = tempnam(sys_get_temp_dir(), 'pbpd').'.xlsx';
        file_put_contents($path, $response->streamedContent());
        $rows = IOFactory::load($path)->getActiveSheet()->toArray(null, true, false, false);
        @unlink($path);

        return $rows;
    }

    private function grantView(): void
    {
        app(PlatformPermissionService::class)->bootstrapGrant(
            $this->supplier->fresh(),
            PlatformPermissionService::PROVIDER_BILLING_VIEW,
            new GrantExplicitPermissionCommand,
        );
    }
}
