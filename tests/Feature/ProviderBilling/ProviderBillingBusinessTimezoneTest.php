<?php

declare(strict_types=1);

namespace Tests\Feature\ProviderBilling;

use App\Models\User;
use App\Modules\Accounts\Models\ProviderBillingCapturer;
use App\Modules\Accounts\Models\ProviderBillingEntry;
use App\Modules\Accounts\ValueObjects\ProviderBillingBusinessTime;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Console\GrantExplicitPermissionCommand;
use App\Platform\Tokens\Services\PairingService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use LogicException;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\Feature\Concerns\EnrolsTwoFactor;
use Tests\TestCase;

/**
 * Supplier money is filed on the BUSINESS calendar — Europe/Istanbul, UTC+3 —
 * whatever the application timezone is.
 *
 * The application runs in UTC here, as it does by default. Every case sits on
 * the three hours where the two calendars disagree about the date: between
 * 21:00 UTC and midnight UTC it is already tomorrow for the supplier, and on
 * the last day of a month it is already next month.
 *
 * `paid_on` comes from the verified provider payment time, else the capture
 * time; `billing_month` is always `Y-m` of `paid_on`; the ledger's days, its
 * default month, the export and the dashboard's finance days all read that
 * same calendar. The invoice due date is a date the provider stated and is
 * never converted.
 */
final class ProviderBillingBusinessTimezoneTest extends TestCase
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
        $this->assertSame('UTC', config('app.timezone'), 'these cases are about UTC disagreeing with Istanbul');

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
        ], now()->addYear())->plainTextToken;
    }

    // ---- the capture time, around local midnight ----------------------------------

    public function test_a_capture_after_local_midnight_is_filed_on_the_local_day(): void
    {
        // 21:30 UTC on 30 September is 00:30 on 1 October in Istanbul.
        $this->travelTo(CarbonImmutable::parse('2026-09-30 21:30:00', 'UTC'));

        $this->capture(['due_date' => '2026-10-02'])->assertStatus(201);

        $entry = ProviderBillingEntry::query()->sole();
        $this->assertSame('2026-10-01', $entry->paid_on->toDateString());
        $this->assertSame('2026-10', $entry->billing_month);
        $this->assertSame('2026-09-30 21:30:00', $entry->recorded_at->toDateTimeString(), 'the instant is stored as it was');
        $this->assertSame('2026-10-02', $entry->due_date->toDateString(), 'a stated date is never converted');
    }

    public function test_a_capture_before_local_midnight_stays_on_its_day(): void
    {
        // 20:30 UTC = 23:30 in Istanbul, still 30 September.
        $this->travelTo(CarbonImmutable::parse('2026-09-30 20:30:00', 'UTC'));

        $this->capture(['due_date' => '2026-10-02'])->assertStatus(201);

        $entry = ProviderBillingEntry::query()->sole();
        $this->assertSame('2026-09-30', $entry->paid_on->toDateString());
        $this->assertSame('2026-09', $entry->billing_month);
    }

    // ---- a verified provider payment is authoritative -----------------------------

    public function test_a_verified_payment_with_an_offset_is_filed_on_its_local_day(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-01 09:00:00', 'UTC'));

        // 23:30 at +02:00 is 21:30 UTC is 00:30 on 1 October in Istanbul.
        $this->capture($this->attributed('2026-09-30T23:30:00+02:00'))->assertStatus(201);

        $entry = ProviderBillingEntry::query()->sole();
        $this->assertSame('2026-10-01', $entry->paid_on->toDateString());
        $this->assertSame('2026-10', $entry->billing_month);
        $this->assertSame('2026-09-30 21:30:00', $entry->provider_paid_at->setTimezone('UTC')->toDateTimeString());
    }

    /**
     * A 00:xx capture of a 23:xx payment: the capture is already tomorrow on
     * the business calendar, the payment is still today, and the payment
     * decides. The registration keeps its own day in the file.
     */
    public function test_a_capture_just_after_midnight_of_a_payment_just_before_it_files_the_payment_day(): void
    {
        // Captured 00:20 on 1 October local (21:20 UTC on 30 September).
        $this->travelTo(CarbonImmutable::parse('2026-09-30 21:20:00', 'UTC'));

        // Paid 23:40 on 30 September local.
        $this->capture($this->attributed('2026-09-30T23:40:00+03:00'))->assertStatus(201);

        $entry = ProviderBillingEntry::query()->sole();
        $this->assertSame('2026-09-30', $entry->paid_on->toDateString(), 'the verified payment decides the day');
        $this->assertSame('2026-09', $entry->billing_month);
        $this->assertSame(['2026-09-30'], array_column($this->summary('2026-09')['days'], 'date'));
        $this->assertSame([], $this->summary('2026-10')['days'], 'nothing in October');
        // تاريخ دفع المورد is the registration — 1 October locally.
        $this->assertSame('2026-10-01', $this->exportRow('2026-09')[8]);
    }

    // ---- Starlink's offset-less paymentDate is UTC, explicitly ---------------------

    /**
     * An offset-less `paymentDate` names a UTC instant, whatever the process
     * timezone is. It used to be read in `APP_TIMEZONE`: here, New York, where
     * 19:30 is 23:30 UTC and 02:30 on 1 October in Istanbul — the next day,
     * and the next month.
     *
     * The invoice due date on the same capture is a stated calendar date and
     * stays exactly as the provider wrote it — 30 September — although 22:30
     * UTC is already 1 October in Istanbul.
     */
    public function test_an_offset_less_payment_date_is_utc_whatever_the_process_timezone(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-01 09:00:00', 'UTC'));
        $zone = date_default_timezone_get();

        try {
            date_default_timezone_set('America/New_York');
            config()->set('app.timezone', 'America/New_York');
            $this->capture($this->attributed('2026-09-30T19:30:00.534925', '2026-09-30T22:30:00'))->assertStatus(201);
        } finally {
            date_default_timezone_set($zone);
            config()->set('app.timezone', $zone);
        }

        $entry = ProviderBillingEntry::query()->sole();
        $this->assertSame('2026-09-30', $entry->paid_on->toDateString(), '19:30 UTC is 22:30 on the 30th in Istanbul');
        $this->assertSame('2026-09', $entry->billing_month);
        $this->assertSame($entry->paid_on->format('Y-m'), $entry->billing_month);
        $this->assertSame('2026-09-30', $entry->due_date->toDateString(), 'a stated date is not moved onto the business calendar');
        $this->assertSame('2026-09-30', $entry->invoices()->sole()->invoice_due_at->toDateString());
    }

    /**
     * The same payment stated with its offset is the same instant, and the
     * business day is derived from the instant only: 19:30 UTC as 22:30+03:00.
     */
    public function test_an_explicit_offset_names_the_same_instant_and_the_same_day(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-01 09:00:00', 'UTC'));

        $this->capture($this->attributed('2026-09-30T22:30:00+03:00'))->assertStatus(201);

        $entry = ProviderBillingEntry::query()->sole();
        $this->assertSame('2026-09-30 19:30:00', $entry->provider_paid_at->copy()->setTimezone('UTC')->toDateTimeString(), 'the stated instant, stored as that instant');
        $this->assertSame('2026-09-30', $entry->paid_on->toDateString());
        $this->assertSame('2026-09', $entry->billing_month);
    }

    // ---- the invariant, and every reader agreeing ---------------------------------

    public function test_the_month_is_always_the_month_of_the_day(): void
    {
        foreach (['2026-09-30 20:59:59', '2026-09-30 21:00:00', '2026-10-31 20:59:59', '2026-10-31 21:00:01'] as $i => $utc) {
            $this->travelTo(CarbonImmutable::parse($utc, 'UTC'));
            $this->capture(['due_date' => '2026-10-15', 'submission_uuid' => (string) Str::uuid(), 'acc' => self::ACC.$i])->assertStatus(201);
        }

        $rows = ProviderBillingEntry::query()->orderBy('id')->get();
        $this->assertSame(['2026-09-30', '2026-10-01', '2026-10-31', '2026-11-01'], $rows->map(fn ($e): string => $e->paid_on->toDateString())->all());
        foreach ($rows as $entry) {
            $this->assertSame($entry->paid_on->format('Y-m'), $entry->billing_month);
        }
    }

    public function test_the_ledger_opens_on_the_server_s_business_month(): void
    {
        // 22:00 UTC on 31 October is 01:00 on 1 November in Istanbul: the
        // browser of somebody in UTC would still say October.
        $this->travelTo(CarbonImmutable::parse('2026-10-31 22:00:00', 'UTC'));
        $this->capture(['due_date' => '2026-11-02'])->assertStatus(201);

        $summary = $this->summary(null);

        $this->assertSame('2026-11', $summary['month']);
        $this->assertSame('Europe/Istanbul', $summary['timezone']);
        $this->assertSame(['2026-11-01'], array_column($summary['days'], 'date'));
        $this->assertSame('115.00', $summary['total_amount_usd']);
    }

    public function test_the_ledger_presents_instants_on_the_business_calendar(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-09-30 21:30:00', 'UTC'));
        $this->capture(['due_date' => '2026-10-02'])->assertStatus(201);

        $this->grantView();
        $this->signInVerified($this->supplier->fresh());
        $row = $this->getJson('/api/accounts/provider-billing/entries?month=2026-10')->assertOk()->json('data.0');

        $this->assertSame('2026-10-01T00:30:00+03:00', $row['recorded_at']);
        $this->assertSame('2026-10-01', $row['provider_paid_on']);
    }

    public function test_the_dashboard_finance_days_are_the_ledger_s_days(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-09-30 21:30:00', 'UTC'));
        $this->capture(['due_date' => '2026-10-02'])->assertStatus(201);

        $this->grantView();
        $this->signInVerified($this->supplier->fresh());
        // "Today" at 21:40 UTC on 30 September is 1 October for the business.
        $this->travelTo(CarbonImmutable::parse('2026-09-30 21:40:00', 'UTC'));
        $finance = $this->getJson('/api/platform/dashboard/analytics?period=today')->assertOk()->json('finance');

        $this->assertSame('Europe/Istanbul', $finance['timezone']);
        $this->assertSame(['2026-10-01'], array_column($finance['daily'], 'date'));
        $this->assertSame(1, $finance['entry_count']);
        $this->assertSame('115.00', $finance['total_amount_usd']);
    }

    public function test_an_invalid_business_timezone_refuses_rather_than_filing_in_utc(): void
    {
        config()->set('accounts.provider_billing.business_timezone', 'Mars/Olympus');

        $this->expectException(LogicException::class);
        ProviderBillingBusinessTime::zone();
    }

    public function test_the_canonical_zone_is_turkey_syria_time(): void
    {
        $this->assertSame('Europe/Istanbul', ProviderBillingBusinessTime::zone());
        $this->assertSame('Europe/Istanbul', ProviderBillingBusinessTime::CANONICAL);
        $this->assertSame('+03:00', CarbonImmutable::parse('2026-01-15 12:00:00', 'UTC')->setTimezone(ProviderBillingBusinessTime::zone())->format('P'), 'no daylight saving: +03:00 in winter');
        $this->assertSame('+03:00', CarbonImmutable::parse('2026-07-15 12:00:00', 'UTC')->setTimezone(ProviderBillingBusinessTime::zone())->format('P'), 'and in summer');
    }

    // ---- helpers ------------------------------------------------------------------

    /** @return array<string,mixed> */
    private function attributed(string $paidAt, string $invoiceDue = '2026-09-30T02:24:21.838679+00:00'): array
    {
        return [
            'due_date' => '2026-09-30',
            'provider_payment' => [
                'publicId' => '11111111-2222-4333-8444-555555555555',
                'status' => 'Captured',
                'amount' => '115',
                'currencyCode' => 'EUR',
                'paymentDate' => $paidAt,
                'appliedInvoiceNumbers' => ['INV-SYNTH-1'],
            ],
            'provider_invoices' => [[
                'payableEntityReferenceId' => 'INV-SYNTH-1',
                'accountNumber' => self::ACC,
                'paymentDueDate' => $invoiceDue,
                'payableEntityCreatedDate' => '2026-09-30T02:24:21.988951+00:00',
                'totalAmount' => '115',
                'isoCurrencyCode' => 'EUR',
            ]],
        ];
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

    /** @return array<string,mixed> */
    private function summary(?string $month): array
    {
        $this->grantView();
        $this->signInVerified($this->supplier->fresh());

        return $this->getJson('/api/accounts/provider-billing/summary'.($month === null ? '' : '?month='.$month))
            ->assertOk()->json();
    }

    /** @return list<string|null> */
    private function exportRow(string $month): array
    {
        $this->grantView();
        $this->signInVerified($this->supplier->fresh());
        $response = $this->get('/api/accounts/provider-billing/export?month='.$month);
        $response->assertOk();

        $path = tempnam(sys_get_temp_dir(), 'pbtz').'.xlsx';
        file_put_contents($path, $response->streamedContent());
        $book = IOFactory::load($path);
        $rows = $book->getActiveSheet()->toArray(null, true, false, false);
        $book->disconnectWorksheets();
        @unlink($path);

        return $rows[1];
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
