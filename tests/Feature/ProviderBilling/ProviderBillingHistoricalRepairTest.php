<?php

declare(strict_types=1);

namespace Tests\Feature\ProviderBilling;

use App\Models\User;
use App\Modules\Accounts\Models\ProviderBillingEntry;
use App\Modules\Accounts\Models\ProviderBillingEntryInvoice;
use App\Modules\Accounts\Services\ProviderBilling\Repair\ProviderBillingRepairPlanner;
use App\Modules\Accounts\Services\ProviderBilling\Repair\ProviderBillingRepairService;
use App\Modules\Accounts\Services\ProviderBilling\Repair\RepairDecision;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Repairing history, and the far larger set of rows it must refuse to touch.
 *
 * The one-off pass exists because the old extension stored the account's
 * `nextDueDate` as `due_date` — the invoice that was NOT paid — and never sent
 * a payment id at all. What it may do is narrow on purpose: it writes
 * attribution and dates, and nothing that is money or identity.
 */
final class ProviderBillingHistoricalRepairTest extends TestCase
{
    use RefreshDatabase;

    private const ACC = 'ACC-SYNTH-1000001-20002-13';

    private const PAY = '11111111-2222-4333-8444-555555555555';

    private User $operator;

    private ProviderBillingRepairService $repairs;

    protected function setUp(): void
    {
        parent::setUp();

        $this->operator = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_admin' => true]);
        $this->repairs = app(ProviderBillingRepairService::class);
    }

    // ---- what a repair writes ------------------------------------------------

    public function test_a_proven_repair_rewrites_the_dates_and_attaches_the_invoice(): void
    {
        $entry = $this->legacyEntry();

        $this->repairs->apply($this->operator, $entry, $this->decision());

        $entry->refresh();

        $this->assertSame(self::PAY, $entry->provider_payment_public_id);
        $this->assertSame('2026-09-09 12:48:16', $entry->provider_paid_at->toDateTimeString());
        $this->assertSame('2026-09-09', $entry->paid_on->toDateString());
        $this->assertSame('2026-09', $entry->billing_month);
        // The repair itself: it named 9 October, and 2 September was paid.
        $this->assertSame('2026-09-02', $entry->due_date->toDateString());
        $this->assertSame(ProviderBillingEntry::ATTRIBUTION_ATTRIBUTED, $entry->invoice_attribution_state);

        $invoice = $entry->invoices()->sole();
        $this->assertSame('INV-SYNTH-SEP', $invoice->invoice_number);
        $this->assertSame('2026-09-02', $invoice->invoice_due_at->toDateString());
    }

    /**
     * Everything that says WHICH payment this is, or how much, is untouched.
     *
     * This is attribution and date repair. A pass that could also move an
     * amount, an ACC or an actor would be a financial rewrite wearing a
     * maintenance label, so the assertion is exhaustive rather than
     * representative.
     */
    public function test_a_repair_changes_nothing_about_identity_or_money(): void
    {
        $untouchable = [
            'acc_snapshot', 'amount_usd', 'operation_type', 'billing_account',
            'account_billing_account_snapshot', 'recorded_by_user_id', 'recorded_at',
            'supplier_note', 'public_id', 'submission_uuid', 'match_state',
            'starlink_account_id', 'provider_login_snapshot', 'provider_currency',
        ];

        $entry = $this->legacyEntry();
        // RAW attributes, not accessors: a cast column comes back as a fresh
        // Carbon instance every read, so comparing the objects would fail on
        // identity while proving nothing about the stored value.
        $before = array_intersect_key($entry->fresh()->getRawOriginal(), array_flip($untouchable));

        $this->repairs->apply($this->operator, $entry, $this->decision());

        $after = array_intersect_key($entry->fresh()->getRawOriginal(), array_flip($untouchable));

        $this->assertSame($before, $after);
        $this->assertCount(count($untouchable), $before, 'every named column was actually read');
    }

    /** The audit row is the only record these values ever changed. */
    public function test_a_repair_is_audited_with_its_before_and_after(): void
    {
        $entry = $this->legacyEntry();

        $this->repairs->apply($this->operator, $entry, $this->decision());

        $row = DB::table('audit_events')
            ->where('action', 'provider_billing.entry.attribution_repaired')
            ->sole();
        $meta = json_decode((string) $row->metadata, true);

        $this->assertSame('success', $row->result);
        $this->assertSame($this->operator->id, $row->actor_user_id);
        $this->assertSame($entry->public_id, $meta['entry_public_id']);
        $this->assertSame('historical_invoice_attribution_repair', $meta['repair_reason']);

        $this->assertSame('2026-10-09', $meta['previous']['due_date']);
        $this->assertSame('2026-09-02', $meta['new']['due_date']);
        $this->assertNull($meta['previous']['provider_payment_public_id']);
        $this->assertSame(self::PAY, $meta['new']['provider_payment_public_id']);
        $this->assertSame(ProviderBillingEntry::ATTRIBUTION_LEGACY, $meta['previous']['invoice_attribution_state']);

        // No provider session material, ever — the audit log is read by people
        // who are not finance and never by anybody who needs a credential.
        $flat = strtolower(json_encode($meta, JSON_UNESCAPED_UNICODE));
        foreach (['cookie', 'authorization', 'bearer', 'token', 'password'] as $secret) {
            $this->assertStringNotContainsString($secret, $flat);
        }
    }

    /** A repair is one transaction: the row and its invoices, or neither. */
    public function test_a_failed_invoice_write_rolls_the_whole_repair_back(): void
    {
        $entry = $this->legacyEntry();

        // Two invoices with the same number cannot both attach — the unique
        // index refuses the second, and the first must not survive alone.
        $decision = RepairDecision::repaired(
            self::PAY,
            CarbonImmutable::parse('2026-09-09T12:48:16'),
            '2026-09-09', '2026-09', '2026-09-02',
            [$this->invoiceRow('INV-DUPLICATE'), $this->invoiceRow('INV-DUPLICATE')],
        );

        try {
            $this->repairs->apply($this->operator, $entry, $decision);
            $this->fail('a duplicate invoice number must not be accepted');
        } catch (\Throwable) {
            // expected
        }

        $entry->refresh();

        $this->assertSame(ProviderBillingEntry::ATTRIBUTION_LEGACY, $entry->invoice_attribution_state);
        $this->assertSame('2026-10-09', $entry->due_date->toDateString(), 'the wrong date survives, unrepaired');
        $this->assertNull($entry->provider_payment_public_id);
        $this->assertSame(0, ProviderBillingEntryInvoice::query()->count());
    }

    /** A decision that is not repairable may not be applied at all. */
    public function test_an_unproven_decision_is_refused_by_the_writer(): void
    {
        $entry = $this->legacyEntry();

        foreach ([
            RepairDecision::AMBIGUOUS, RepairDecision::PAYMENT_NOT_FOUND,
            RepairDecision::INVOICE_NOT_FOUND, RepairDecision::CONFLICT,
            RepairDecision::MANUAL_REVIEW, RepairDecision::ALREADY_REPAIRED,
        ] as $result) {
            try {
                $this->repairs->apply($this->operator, $entry, RepairDecision::refused($result, 'x'));
                $this->fail("{$result} must never reach the writer");
            } catch (\InvalidArgumentException) {
                // expected
            }
        }

        $this->assertSame(ProviderBillingEntry::ATTRIBUTION_LEGACY,
            $entry->fresh()->invoice_attribution_state);
    }

    // ---- idempotency ---------------------------------------------------------

    /**
     * Running the pass twice is safe.
     *
     * The second run plans against a row that now names its payment, and the
     * planner answers `already_repaired` before any write is contemplated.
     */
    public function test_a_second_pass_reports_already_repaired_and_writes_nothing(): void
    {
        $entry = $this->legacyEntry();
        $this->repairs->apply($this->operator, $entry, $this->decision());

        $after = $entry->fresh()->getAttributes();

        $second = app(ProviderBillingRepairPlanner::class)->plan($entry->fresh(), $this->snapshot());

        $this->assertSame(RepairDecision::ALREADY_REPAIRED, $second->result);
        $this->assertSame($after, $entry->fresh()->getAttributes(), 'planning alone mutates nothing');
        $this->assertSame(1, ProviderBillingEntryInvoice::query()->count());
        $this->assertSame(1, DB::table('audit_events')
            ->where('action', 'provider_billing.entry.attribution_repaired')->count());
    }

    // ---- the end-to-end pass -------------------------------------------------

    /**
     * Two legacy rows on one ACC, and one payment between them.
     *
     * The first claims it; the second then finds nothing unclaimed and is left
     * alone. Without the claim check both would have "uniquely" matched the
     * same payment and one real payment would have been recorded twice.
     */
    public function test_one_payment_cannot_be_claimed_by_two_rows(): void
    {
        $first = $this->legacyEntry();
        $second = $this->legacyEntry();

        $planner = app(ProviderBillingRepairPlanner::class);

        $decision = $planner->plan($first, $this->snapshot());
        $this->assertSame(RepairDecision::REPAIRED, $decision->result);
        $this->repairs->apply($this->operator, $first, $decision);

        $again = $planner->plan($second, $this->snapshot(), [self::PAY]);

        $this->assertSame(RepairDecision::PAYMENT_NOT_FOUND, $again->result);
        $this->assertSame(ProviderBillingEntry::ATTRIBUTION_LEGACY,
            $second->fresh()->invoice_attribution_state);
    }

    // ---- helpers -------------------------------------------------------------

    private function legacyEntry(): ProviderBillingEntry
    {
        $entry = new ProviderBillingEntry;
        foreach ([
            'public_id' => (string) Str::ulid(),
            'submission_uuid' => (string) Str::uuid(),
            'acc_snapshot' => self::ACC,
            'billing_account' => 'bg.9',
            'amount_usd' => '115.00',
            'billing_month' => '2026-09',
            'paid_on' => '2026-09-09',
            // What the old extension stored: the account's NEXT due date.
            'due_date' => '2026-10-09',
            'provider_currency' => 'EUR',
            'provider_login_snapshot' => 'bg-9@example.test',
            'operation_type' => ProviderBillingEntry::OPERATION_BILLING_ACCOUNT,
            'match_state' => ProviderBillingEntry::UNMATCHED,
            'recorded_by_user_id' => $this->operator->id,
            'recorded_at' => '2026-09-09 13:05:00',
        ] as $key => $value) {
            $entry->{$key} = $value;
        }
        $entry->save();

        return $entry;
    }

    private function decision(): RepairDecision
    {
        return RepairDecision::repaired(
            self::PAY,
            CarbonImmutable::parse('2026-09-09T12:48:16'),
            '2026-09-09',
            '2026-09',
            '2026-09-02',
            [$this->invoiceRow('INV-SYNTH-SEP')],
        );
    }

    /** @return array<string,mixed> */
    private function invoiceRow(string $number): array
    {
        return [
            'invoice_number' => $number,
            'account_number_snapshot' => self::ACC,
            'invoice_created_at' => '2026-09-02 02:24:21',
            'invoice_due_at' => '2026-09-02',
            'invoice_total_amount' => '95.00',
            'invoice_currency' => 'EUR',
            'invoice_type_raw' => 5,
            'invoice_status_raw' => 2,
        ];
    }

    /** @return array<string,mixed> */
    private function snapshot(): array
    {
        return [
            'payments' => [[
                'publicId' => self::PAY,
                'status' => 'Captured',
                'amount' => 95,
                'currencyCode' => 'EUR',
                'paymentDate' => '2026-09-09T12:48:16',
                'appliedInvoiceNumbers' => ['INV-SYNTH-SEP'],
            ]],
            'invoices' => [[
                'payableEntityReferenceId' => 'INV-SYNTH-SEP',
                'accountNumber' => self::ACC,
                'paymentDueDate' => '2026-09-02T02:24:21.838679+00:00',
                'payableEntityCreatedDate' => '2026-09-02T02:24:21.988951+00:00',
                'totalAmount' => 95,
                'isoCurrencyCode' => 'EUR',
                'payableEntityType' => 5,
                'payableEntityStatus' => 2,
            ]],
        ];
    }
}
