<?php

declare(strict_types=1);

namespace Tests\Unit\Accounts;

use App\Modules\Accounts\Models\ProviderBillingEntry;
use App\Modules\Accounts\Services\ProviderBilling\Repair\ProviderBillingRepairPlanner;
use App\Modules\Accounts\Services\ProviderBilling\Repair\RepairDecision;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Deciding whether a legacy row can be repaired — and refusing when it cannot.
 *
 * ## What history actually has
 *
 * No revision of the supplier extension ever sent `provider_payment_public_id`
 * or `provider_processor_charge_id`, so both exact keys are NULL on every
 * legacy row. What survives is the ACC, `recorded_at`, and a `due_date` taken
 * from the account's `nextDueDate` — which names the wrong invoice and so
 * cannot help identify the right payment either.
 *
 * ## So identity is UNIQUENESS, not resemblance
 *
 * A payment is identified when, inside one ACC's own history, exactly ONE
 * `Captured` payment sits in the window ending at `recorded_at` and is not
 * already claimed by another entry. The "exactly one" is the identity; the
 * window only bounds the search.
 *
 * Amount is deliberately absent from that rule. The HARs show three `Captured`
 * payments of exactly 95 EUR on one account, and LEVANT's `amount_usd` is the
 * whole-dollar cost the supplier typed rather than the provider's charge — the
 * two are different quantities in possibly different currencies, so comparing
 * them would be worse than not comparing them.
 *
 * Two candidates means two payments this row could be. That is not a tie to
 * break; it is the absence of an answer, and the row is left exactly as it is.
 */
final class ProviderBillingRepairPlannerTest extends TestCase
{
    private const ACC = 'ACC-SYNTH-1000001-20002-13';

    private const PAY_A = '11111111-2222-4333-8444-555555555555';

    private const PAY_B = '99999999-8888-4777-8666-555555555555';

    private ProviderBillingRepairPlanner $planner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->planner = new ProviderBillingRepairPlanner;
    }

    // ---- the repairable case ------------------------------------------------

    public function test_a_single_captured_payment_in_the_window_is_repairable(): void
    {
        $decision = $this->plan(
            $this->entry(recordedAt: '2026-09-09 13:05:00', dueDate: '2026-10-09'),
            $this->snapshot(
                payments: [$this->payment(self::PAY_A, '2026-09-09T12:48:16', ['INV-SYNTH-SEP'])],
                invoices: [$this->invoice('INV-SYNTH-SEP', '2026-09-02')],
            ),
        );

        $this->assertSame(RepairDecision::REPAIRED, $decision->result);
        $this->assertSame(self::PAY_A, $decision->paymentPublicId);
        $this->assertSame('2026-09-09 12:48:16', $decision->paidAt?->toDateTimeString());
        $this->assertSame(['INV-SYNTH-SEP'], array_column($decision->invoices, 'invoice_number'));
        // The whole point: the stored date named the NEXT invoice; the paid one
        // was due a week earlier.
        $this->assertSame('2026-09-02', $decision->dueDate);
    }

    /** The day and month follow the payment, exactly as a live capture does. */
    public function test_the_repair_refiles_the_row_onto_the_payment_day(): void
    {
        $decision = $this->plan(
            // Recorded the next morning; paid late on the 30th — 22:10 on the
            // business calendar (+03:00), the conversion a live capture makes.
            $this->entry(recordedAt: '2026-10-01 09:15:00', billingMonth: '2026-10'),
            $this->snapshot(
                payments: [$this->payment(self::PAY_A, '2026-09-30T22:10:00+03:00', ['INV-SYNTH-SEP'])],
                invoices: [$this->invoice('INV-SYNTH-SEP', '2026-09-30')],
            ),
        );

        $this->assertSame(RepairDecision::REPAIRED, $decision->result);
        $this->assertSame('2026-09-30', $decision->paidOn);
        $this->assertSame('2026-09', $decision->billingMonth);
    }

    // ---- refusals -----------------------------------------------------------

    /**
     * Two candidates is the absence of an answer.
     *
     * The row could be either payment, and there is nothing in what history
     * stored that distinguishes them — no payment id, no processor id, and an
     * amount that was never the provider's amount to begin with.
     */
    public function test_two_captured_payments_in_the_window_are_ambiguous(): void
    {
        $decision = $this->plan(
            $this->entry(recordedAt: '2026-09-09 13:05:00'),
            $this->snapshot(
                payments: [
                    $this->payment(self::PAY_A, '2026-09-09T12:48:16', ['INV-SYNTH-SEP']),
                    $this->payment(self::PAY_B, '2026-09-09T09:20:00', ['INV-SYNTH-AUG']),
                ],
                invoices: [
                    $this->invoice('INV-SYNTH-SEP', '2026-09-02'),
                    $this->invoice('INV-SYNTH-AUG', '2026-08-02'),
                ],
            ),
        );

        $this->assertSame(RepairDecision::AMBIGUOUS, $decision->result);
        $this->assertNull($decision->paymentPublicId);
        $this->assertSame([], $decision->invoices);
    }

    /**
     * An identical amount does not break the tie.
     *
     * Stated as its own test because "just pick the one whose amount matches"
     * is the obvious shortcut, and the evidence shows an account holding three
     * Captured payments of exactly 95 EUR.
     */
    public function test_a_matching_amount_does_not_break_a_tie(): void
    {
        $decision = $this->plan(
            $this->entry(recordedAt: '2026-09-09 13:05:00', amount: '95.00'),
            $this->snapshot(
                payments: [
                    $this->payment(self::PAY_A, '2026-09-09T12:48:16', ['INV-SYNTH-SEP'], amount: 95),
                    $this->payment(self::PAY_B, '2026-09-09T09:20:00', ['INV-SYNTH-AUG'], amount: 95),
                ],
                invoices: [
                    $this->invoice('INV-SYNTH-SEP', '2026-09-02'),
                    $this->invoice('INV-SYNTH-AUG', '2026-08-02'),
                ],
            ),
        );

        $this->assertSame(RepairDecision::AMBIGUOUS, $decision->result);
    }

    /** Nor does being the closest in time. */
    public function test_the_nearest_payment_does_not_win(): void
    {
        $decision = $this->plan(
            $this->entry(recordedAt: '2026-09-09 13:05:00'),
            $this->snapshot(
                payments: [
                    // One minute before the capture, and one three hours before.
                    $this->payment(self::PAY_A, '2026-09-09T13:04:00', ['INV-SYNTH-SEP']),
                    $this->payment(self::PAY_B, '2026-09-09T10:04:00', ['INV-SYNTH-AUG']),
                ],
                invoices: [
                    $this->invoice('INV-SYNTH-SEP', '2026-09-02'),
                    $this->invoice('INV-SYNTH-AUG', '2026-08-02'),
                ],
            ),
        );

        $this->assertSame(RepairDecision::AMBIGUOUS, $decision->result);
    }

    public function test_no_captured_payment_is_payment_not_found(): void
    {
        $decision = $this->plan(
            $this->entry(recordedAt: '2026-09-09 13:05:00'),
            $this->snapshot(payments: [], invoices: []),
        );

        $this->assertSame(RepairDecision::PAYMENT_NOT_FOUND, $decision->result);
    }

    /** A payment that never succeeded is not a candidate at all. */
    public function test_a_failed_payment_is_not_a_candidate(): void
    {
        $decision = $this->plan(
            $this->entry(recordedAt: '2026-09-09 13:05:00'),
            $this->snapshot(
                payments: [$this->payment(self::PAY_A, '2026-09-09T12:48:16', [], status: 'Failed')],
                invoices: [],
            ),
        );

        $this->assertSame(RepairDecision::PAYMENT_NOT_FOUND, $decision->result);
    }

    /**
     * A payment made AFTER the row was recorded cannot be the one it records.
     *
     * The supplier pays and then captures, so the order is fixed. A small
     * forward tolerance absorbs clock and timezone skew between the provider's
     * stamp and ours; beyond that the payment belongs to a later capture.
     */
    public function test_a_payment_after_the_capture_is_not_a_candidate(): void
    {
        $decision = $this->plan(
            $this->entry(recordedAt: '2026-09-09 13:05:00'),
            $this->snapshot(
                payments: [$this->payment(self::PAY_A, '2026-09-11T12:48:16', ['INV-SYNTH-SEP'])],
                invoices: [$this->invoice('INV-SYNTH-SEP', '2026-09-02')],
            ),
        );

        $this->assertSame(RepairDecision::PAYMENT_NOT_FOUND, $decision->result);
    }

    /** ...and one from long before belongs to some other, older capture. */
    public function test_a_payment_far_before_the_capture_is_not_a_candidate(): void
    {
        $decision = $this->plan(
            $this->entry(recordedAt: '2026-09-09 13:05:00'),
            $this->snapshot(
                payments: [$this->payment(self::PAY_A, '2026-07-09T12:48:16', ['INV-SYNTH-JUL'])],
                invoices: [$this->invoice('INV-SYNTH-JUL', '2026-07-02')],
            ),
        );

        $this->assertSame(RepairDecision::PAYMENT_NOT_FOUND, $decision->result);
    }

    /**
     * A payment another entry already claims is not available to this one.
     *
     * Two legacy rows on one ACC would otherwise both "uniquely" match the same
     * payment and both be repaired onto it, which would be one payment recorded
     * twice.
     */
    public function test_a_payment_claimed_by_another_entry_is_excluded(): void
    {
        $decision = $this->plan(
            $this->entry(recordedAt: '2026-09-09 13:05:00'),
            $this->snapshot(
                payments: [$this->payment(self::PAY_A, '2026-09-09T12:48:16', ['INV-SYNTH-SEP'])],
                invoices: [$this->invoice('INV-SYNTH-SEP', '2026-09-02')],
            ),
            claimed: [self::PAY_A],
        );

        $this->assertSame(RepairDecision::PAYMENT_NOT_FOUND, $decision->result);
    }

    /** The invoices the payment names must actually be found. */
    public function test_an_unresolvable_applied_invoice_is_invoice_not_found(): void
    {
        $decision = $this->plan(
            $this->entry(recordedAt: '2026-09-09 13:05:00'),
            $this->snapshot(
                payments: [$this->payment(self::PAY_A, '2026-09-09T12:48:16', ['INV-SYNTH-SEP'])],
                invoices: [$this->invoice('INV-SYNTH-OTHER', '2026-09-02')],
            ),
        );

        $this->assertSame(RepairDecision::INVOICE_NOT_FOUND, $decision->result);
        $this->assertSame([], $decision->invoices);
    }

    /** An invoice naming another ACC stops the repair rather than joining it. */
    public function test_an_invoice_for_another_acc_is_a_conflict(): void
    {
        $decision = $this->plan(
            $this->entry(recordedAt: '2026-09-09 13:05:00'),
            $this->snapshot(
                payments: [$this->payment(self::PAY_A, '2026-09-09T12:48:16', ['INV-SYNTH-SEP'])],
                invoices: [$this->invoice('INV-SYNTH-SEP', '2026-09-02', acc: 'ACC-SYNTH-9999999-90009-91')],
            ),
        );

        $this->assertSame(RepairDecision::CONFLICT, $decision->result);
    }

    /**
     * A payment that succeeded but whose invoices Starlink never published.
     *
     * Not repairable, and not a defect either — but it must not be silently
     * turned into an `unavailable` row. It stays `legacy`, which means "not yet
     * proven".
     */
    public function test_a_captured_payment_with_no_applied_invoices_needs_review(): void
    {
        $decision = $this->plan(
            $this->entry(recordedAt: '2026-09-09 13:05:00'),
            $this->snapshot(
                payments: [$this->payment(self::PAY_A, '2026-09-09T12:48:16', [])],
                invoices: [],
            ),
        );

        $this->assertSame(RepairDecision::MANUAL_REVIEW, $decision->result);
        $this->assertNull($decision->paymentPublicId, 'nothing is written from an unproven row');
    }

    // ---- multiple invoices --------------------------------------------------

    public function test_a_payment_settling_two_invoices_repairs_both(): void
    {
        $decision = $this->plan(
            $this->entry(recordedAt: '2026-09-09 13:05:00'),
            $this->snapshot(
                payments: [$this->payment(self::PAY_A, '2026-09-09T12:48:16', ['INV-SYNTH-APR', 'INV-SYNTH-MAY'])],
                invoices: [
                    $this->invoice('INV-SYNTH-APR', '2026-04-09'),
                    $this->invoice('INV-SYNTH-MAY', '2026-05-09'),
                ],
            ),
        );

        $this->assertSame(RepairDecision::REPAIRED, $decision->result);
        $this->assertCount(2, $decision->invoices);
        // The earliest of the real dates, exactly as a live capture stores it.
        $this->assertSame('2026-04-09', $decision->dueDate);
        // The day is the PAYMENT's, which two invoice dates cannot make ambiguous.
        $this->assertSame('2026-09-09', $decision->paidOn);
    }

    // ---- idempotency --------------------------------------------------------

    /** A row already carrying this exact attribution is left alone. */
    public function test_an_already_attributed_row_matching_the_provider_is_skipped(): void
    {
        $entry = $this->entry(recordedAt: '2026-09-09 13:05:00');
        $entry->invoice_attribution_state = ProviderBillingEntry::ATTRIBUTION_ATTRIBUTED;
        $entry->provider_payment_public_id = self::PAY_A;

        $decision = $this->plan($entry, $this->snapshot(
            payments: [$this->payment(self::PAY_A, '2026-09-09T12:48:16', ['INV-SYNTH-SEP'])],
            invoices: [$this->invoice('INV-SYNTH-SEP', '2026-09-02')],
        ));

        $this->assertSame(RepairDecision::ALREADY_REPAIRED, $decision->result);
    }

    /**
     * An attributed row the provider now contradicts STOPS.
     *
     * Silently overwriting committed attribution with a different payment is
     * the one thing a repair tool must never do — it would rewrite financial
     * history on the strength of a re-run.
     */
    public function test_an_attributed_row_the_provider_contradicts_is_a_conflict(): void
    {
        $entry = $this->entry(recordedAt: '2026-09-09 13:05:00');
        $entry->invoice_attribution_state = ProviderBillingEntry::ATTRIBUTION_ATTRIBUTED;
        $entry->provider_payment_public_id = self::PAY_A;

        $decision = $this->plan($entry, $this->snapshot(
            // The provider no longer reports that payment at all.
            payments: [$this->payment(self::PAY_B, '2026-09-09T12:48:16', ['INV-SYNTH-SEP'])],
            invoices: [$this->invoice('INV-SYNTH-SEP', '2026-09-02')],
        ));

        $this->assertSame(RepairDecision::CONFLICT, $decision->result);
    }

    // ---- helpers ------------------------------------------------------------

    /** @param list<string> $claimed */
    private function plan(ProviderBillingEntry $entry, array $snapshot, array $claimed = []): RepairDecision
    {
        return $this->planner->plan($entry, $snapshot, $claimed);
    }

    private function entry(
        string $recordedAt,
        string $dueDate = '2026-10-09',
        string $amount = '115.00',
        string $billingMonth = '2026-09',
    ): ProviderBillingEntry {
        $entry = new ProviderBillingEntry;
        foreach ([
            'id' => 1,
            'public_id' => (string) Str::ulid(),
            'acc_snapshot' => self::ACC,
            'amount_usd' => $amount,
            'billing_month' => $billingMonth,
            'due_date' => $dueDate,
            'recorded_at' => $recordedAt,
            'invoice_attribution_state' => ProviderBillingEntry::ATTRIBUTION_LEGACY,
        ] as $key => $value) {
            $entry->{$key} = $value;
        }

        return $entry;
    }

    /**
     * @param  list<array<string,mixed>>  $payments
     * @param  list<array<string,mixed>>  $invoices
     * @return array<string,mixed>
     */
    private function snapshot(array $payments, array $invoices): array
    {
        return ['payments' => $payments, 'invoices' => $invoices];
    }

    /**
     * @param  list<string>  $applied
     * @return array<string,mixed>
     */
    private function payment(
        string $publicId,
        string $paidAt,
        array $applied,
        string $status = 'Captured',
        int $amount = 95,
    ): array {
        return [
            'publicId' => $publicId,
            'status' => $status,
            'amount' => $amount,
            'currencyCode' => 'EUR',
            'paymentDate' => $paidAt,
            'appliedInvoiceNumbers' => $applied,
        ];
    }

    /** @return array<string,mixed> */
    private function invoice(string $number, string $due, string $acc = self::ACC): array
    {
        return [
            'payableEntityReferenceId' => $number,
            'accountNumber' => $acc,
            'paymentDueDate' => $due.'T02:24:21.838679+00:00',
            'payableEntityCreatedDate' => $due.'T02:24:21.988951+00:00',
            'totalAmount' => 95,
            'isoCurrencyCode' => 'EUR',
            'payableEntityType' => 5,
            'payableEntityStatus' => 2,
        ];
    }
}
