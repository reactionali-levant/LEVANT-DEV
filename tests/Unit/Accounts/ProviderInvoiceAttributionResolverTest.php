<?php

declare(strict_types=1);

namespace Tests\Unit\Accounts;

use App\Modules\Accounts\Models\ProviderBillingEntry;
use App\Modules\Accounts\Services\ProviderBilling\ProviderInvoiceAttributionResolver;
use Tests\TestCase;

/**
 * The server's verification of which invoice a payment settled.
 *
 * ## Why the server checks at all
 *
 * The extension does the discovery — only it can reach Starlink — so it arrives
 * holding a payment and some invoices and says they belong together. That claim
 * is exactly the kind a server must not take on trust: an extension that picked
 * the wrong invoice, or a request replayed with an invoice swapped in, would
 * write a permanent financial attribution nobody could tell was wrong.
 *
 * So the payment's OWN `appliedInvoiceNumbers` is the authority. An invoice the
 * payment does not name is refused no matter who submitted it, and the refusal
 * is recorded as a conflict rather than silently dropped.
 *
 * ## What it never does
 *
 * Infer. Not by amount — the evidence holds three Captured payments of 95 EUR
 * on one account. Not by date proximity, not by "the most recent invoice", not
 * by billing month. If the exact identifiers do not line up, the answer is a
 * state that says so.
 */
final class ProviderInvoiceAttributionResolverTest extends TestCase
{
    private const ACC = 'ACC-DF-10000001-20002-31';

    private const PAY = '11111111-2222-4333-8444-555555555555';

    private const INV_SEP = 'INV-DF-CYP-SEP-0001';

    private const INV_APR = 'INV-DF-CYP-APR-0001';

    private ProviderInvoiceAttributionResolver $resolver;

    protected function setUp(): void
    {
        parent::setUp();
        $this->resolver = new ProviderInvoiceAttributionResolver;
    }

    // ---- the happy path -----------------------------------------------------

    public function test_one_payment_and_one_invoice_attributes(): void
    {
        $out = $this->resolver->resolve(
            $this->payment([self::INV_SEP]),
            [$this->invoice(self::INV_SEP, '2026-09-09')],
            self::ACC,
        );

        $this->assertSame(ProviderBillingEntry::ATTRIBUTION_ATTRIBUTED, $out->state);
        $this->assertCount(1, $out->invoices);
        $this->assertSame(self::INV_SEP, $out->invoices[0]['invoice_number']);
        $this->assertSame('2026-09-09', $out->invoices[0]['invoice_due_at']);
    }

    /**
     * One payment clearing two overdue months.
     *
     * The rare provider case the whole child table exists for. Both invoices
     * attach; the payment stays one payment.
     */
    public function test_one_payment_and_two_invoices_attributes_both(): void
    {
        $out = $this->resolver->resolve(
            $this->payment([self::INV_APR, self::INV_SEP], amount: '190'),
            [
                $this->invoice(self::INV_SEP, '2026-09-09', total: '95'),
                $this->invoice(self::INV_APR, '2026-04-09', total: '95'),
            ],
            self::ACC,
        );

        $this->assertSame(ProviderBillingEntry::ATTRIBUTION_ATTRIBUTED, $out->state);
        $this->assertCount(2, $out->invoices);

        // The invoice TOTALS are the provider's facts. Nothing here divides the
        // payment between them, and nothing sums them into an amount: a caller
        // that added 95 + 95 and called it supplier cost would be right only by
        // coincidence, and wrong the moment a credit or a partial payment
        // exists.
        $this->assertSame(['95.00', '95.00'], array_column($out->invoices, 'invoice_total_amount'));
        $this->assertArrayNotHasKey('amount_usd', $out->invoices[0]);
        $this->assertArrayNotHasKey('allocated_amount', $out->invoices[0]);
    }

    // ---- the payment must be the exact one, and it must have succeeded ------

    /**
     * A payment the submission does not identify cannot attribute anything.
     *
     * `unavailable` rather than `pending`: with no provider reference there is
     * nothing to come back and enrich later, so calling it pending would
     * promise a resolution that can never arrive.
     */
    public function test_a_submission_with_no_payment_reference_is_unavailable(): void
    {
        $out = $this->resolver->resolve(null, [], self::ACC);

        $this->assertSame(ProviderBillingEntry::ATTRIBUTION_UNAVAILABLE, $out->state);
        $this->assertSame([], $out->invoices);
    }

    /**
     * Only `Captured` counts.
     *
     * Every `Failed` payment in the evidence carries an empty
     * `appliedInvoiceNumbers`, which is the provider being consistent: a
     * payment that did not succeed settled nothing. Attributing one would put
     * an invoice under a charge that never cleared.
     */
    public function test_a_payment_that_is_not_captured_attributes_nothing(): void
    {
        foreach (['Failed', 'Pending', 'Reversed', ''] as $status) {
            $out = $this->resolver->resolve(
                $this->payment([self::INV_SEP], status: $status),
                [$this->invoice(self::INV_SEP, '2026-09-09')],
                self::ACC,
            );

            $this->assertSame(ProviderBillingEntry::ATTRIBUTION_UNAVAILABLE, $out->state,
                "status {$status} must not attribute");
            $this->assertSame([], $out->invoices);
        }
    }

    /** Case matters: the provider writes `Captured`, and nothing else is it. */
    public function test_the_captured_status_is_compared_exactly(): void
    {
        $out = $this->resolver->resolve(
            $this->payment([self::INV_SEP], status: 'captured'),
            [$this->invoice(self::INV_SEP, '2026-09-09')],
            self::ACC,
        );

        $this->assertSame(ProviderBillingEntry::ATTRIBUTION_UNAVAILABLE, $out->state);
    }

    // ---- pending, which is not a failure ------------------------------------

    /**
     * Starlink publishes the invoice link a short time after the charge.
     *
     * The money is already real and is already being recorded. `pending` says
     * "this can be enriched later" — losing a payment because the provider was
     * a minute behind would be far worse than not yet knowing its invoice.
     */
    public function test_a_captured_payment_with_no_applied_invoices_yet_is_pending(): void
    {
        $out = $this->resolver->resolve($this->payment([]), [], self::ACC);

        $this->assertSame(ProviderBillingEntry::ATTRIBUTION_PENDING, $out->state);
        $this->assertSame([], $out->invoices);
    }

    /** The payment names invoices; the extension could not fetch them in time. */
    public function test_applied_numbers_with_no_invoice_snapshots_is_pending(): void
    {
        $out = $this->resolver->resolve($this->payment([self::INV_SEP]), [], self::ACC);

        $this->assertSame(ProviderBillingEntry::ATTRIBUTION_PENDING, $out->state);
        $this->assertSame([], $out->invoices);
    }

    /**
     * Some but not all. Still pending, and nothing is attached.
     *
     * Attaching the half that arrived would present an incomplete attribution
     * as a complete one — a $190 payment showing one $95 invoice reads as a
     * payment that settled $95.
     */
    public function test_a_partially_resolved_multi_invoice_payment_is_pending(): void
    {
        $out = $this->resolver->resolve(
            $this->payment([self::INV_APR, self::INV_SEP], amount: '190'),
            [$this->invoice(self::INV_SEP, '2026-09-09')],
            self::ACC,
        );

        $this->assertSame(ProviderBillingEntry::ATTRIBUTION_PENDING, $out->state);
        $this->assertSame([], $out->invoices);
    }

    // ---- conflict: the identifiers contradict each other --------------------

    /**
     * The central trust check.
     *
     * An invoice the PAYMENT does not name is refused however it arrived. The
     * payment's own `appliedInvoiceNumbers` is the provider's statement of what
     * it settled, and a submission cannot widen it.
     */
    public function test_an_invoice_the_payment_does_not_claim_is_a_conflict(): void
    {
        $out = $this->resolver->resolve(
            $this->payment([self::INV_SEP]),
            [
                $this->invoice(self::INV_SEP, '2026-09-09'),
                $this->invoice('INV-DF-CYP-SMUGGLED', '2026-04-09'),
            ],
            self::ACC,
        );

        $this->assertSame(ProviderBillingEntry::ATTRIBUTION_CONFLICT, $out->state);
        $this->assertSame([], $out->invoices, 'a conflicted submission attaches nothing at all');
        $this->assertNotSame('', $out->note);
    }

    /** An invoice belonging to another account is never quietly attached. */
    public function test_an_invoice_naming_a_different_acc_is_a_conflict(): void
    {
        $out = $this->resolver->resolve(
            $this->payment([self::INV_SEP]),
            [$this->invoice(self::INV_SEP, '2026-09-09', acc: 'ACC-DF-99999999-90009-91')],
            self::ACC,
        );

        $this->assertSame(ProviderBillingEntry::ATTRIBUTION_CONFLICT, $out->state);
        $this->assertSame([], $out->invoices);
    }

    /**
     * An invoice that does not state its account is attached, and said so.
     *
     * The payment→invoice link is exact and is the primary fact; the ACC check
     * is corroboration. Refusing a legitimate attribution because the provider
     * omitted a field would lose real information, so it attaches with the
     * omission recorded rather than pretending it was verified.
     */
    public function test_an_invoice_with_no_acc_attaches_with_a_note(): void
    {
        $out = $this->resolver->resolve(
            $this->payment([self::INV_SEP]),
            [$this->invoice(self::INV_SEP, '2026-09-09', acc: null)],
            self::ACC,
        );

        $this->assertSame(ProviderBillingEntry::ATTRIBUTION_ATTRIBUTED, $out->state);
        $this->assertCount(1, $out->invoices);
        $this->assertStringContainsString('acc', strtolower($out->note));
    }

    // ---- repeats ------------------------------------------------------------

    /** The same invoice twice in one submission collapses to one row. */
    public function test_a_repeated_invoice_number_is_attached_once(): void
    {
        $out = $this->resolver->resolve(
            $this->payment([self::INV_SEP]),
            [
                $this->invoice(self::INV_SEP, '2026-09-09'),
                $this->invoice(self::INV_SEP, '2026-09-09'),
            ],
            self::ACC,
        );

        $this->assertSame(ProviderBillingEntry::ATTRIBUTION_ATTRIBUTED, $out->state);
        $this->assertCount(1, $out->invoices);
    }

    /** A repeat inside the provider's own list is not a missing invoice. */
    public function test_a_repeated_applied_number_does_not_make_it_pending(): void
    {
        $out = $this->resolver->resolve(
            $this->payment([self::INV_SEP, self::INV_SEP]),
            [$this->invoice(self::INV_SEP, '2026-09-09')],
            self::ACC,
        );

        $this->assertSame(ProviderBillingEntry::ATTRIBUTION_ATTRIBUTED, $out->state);
        $this->assertCount(1, $out->invoices);
    }

    // ---- the due date is the invoice's, never the subscription's ------------

    /**
     * The defect this whole feature exists to fix, stated as a rule.
     *
     * The billing HAR shows an account whose `nextDueDate` is 9 October while
     * the payment it actually made settled an invoice due 9 September. Nothing
     * in this resolver reads a subscription or account date — it has none to
     * read, which is the point.
     */
    public function test_the_stored_due_date_is_the_invoices_own(): void
    {
        $out = $this->resolver->resolve(
            $this->payment([self::INV_SEP]),
            [$this->invoice(self::INV_SEP, '2026-09-09') + ['next_due_date' => '2026-10-09']],
            self::ACC,
        );

        $this->assertSame('2026-09-09', $out->invoices[0]['invoice_due_at']);
        $this->assertArrayNotHasKey('next_due_date', $out->invoices[0],
            'a field the resolver does not know must not survive into storage');
    }

    /** A date the provider did not give is null, never today and never guessed. */
    public function test_a_missing_invoice_due_date_stays_null(): void
    {
        $out = $this->resolver->resolve(
            $this->payment([self::INV_SEP]),
            [$this->invoice(self::INV_SEP, null)],
            self::ACC,
        );

        $this->assertSame(ProviderBillingEntry::ATTRIBUTION_ATTRIBUTED, $out->state);
        $this->assertNull($out->invoices[0]['invoice_due_at']);
    }

    /** Provider integers survive as integers, unnamed. */
    public function test_raw_provider_type_and_status_are_kept_verbatim(): void
    {
        $out = $this->resolver->resolve(
            $this->payment([self::INV_SEP]),
            [$this->invoice(self::INV_SEP, '2026-09-09') + [
                'payableEntityType' => 5,
                'payableEntityStatus' => 2,
            ]],
            self::ACC,
        );

        $this->assertSame(5, $out->invoices[0]['invoice_type_raw']);
        $this->assertSame(2, $out->invoices[0]['invoice_status_raw']);
    }

    // ---- helpers ------------------------------------------------------------

    /**
     * @param  list<string>  $applied
     * @return array<string,mixed>
     */
    private function payment(array $applied, string $status = 'Captured', string $amount = '95'): array
    {
        return [
            'publicId' => self::PAY,
            'status' => $status,
            'amount' => $amount,
            'currencyCode' => 'EUR',
            'paymentDate' => '2026-09-09T12:48:16.534925',
            'appliedInvoiceNumbers' => $applied,
        ];
    }

    /** @return array<string,mixed> */
    private function invoice(
        string $number,
        ?string $due,
        ?string $acc = self::ACC,
        string $total = '95',
    ): array {
        return [
            'payableEntityReferenceId' => $number,
            'accountNumber' => $acc,
            'paymentDueDate' => $due === null ? null : $due.'T02:24:21.838679+00:00',
            'payableEntityCreatedDate' => $due === null ? null : $due.'T02:24:21.988951+00:00',
            'totalAmount' => $total,
            'isoCurrencyCode' => 'EUR',
        ];
    }
}
