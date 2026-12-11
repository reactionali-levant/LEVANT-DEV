<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\ProviderBilling;

use App\Modules\Accounts\Models\ProviderBillingEntry;
use App\Modules\Accounts\Models\ProviderBillingEntryInvoice;

/**
 * The invoice side of a payment, shaped for reading.
 *
 * One place, because four surfaces ask the same question — the finance table,
 * the supplier's table, the XLSX and the day view — and a period label computed
 * twice is a period label that eventually disagrees with itself.
 *
 * ## The three periods, and why they are neutral
 *
 * A payment is recorded in a month (`billing_month`, when LEVANT incurred the
 * cost) and settles an invoice with its own due date. Comparing the two gives
 * `previous`, `current` or `later`.
 *
 * They are descriptions, not verdicts. An April invoice settled in September is
 * `previous` — not «تجاوز», not "overdue", not "late". We know the exact date;
 * a judgement adds nothing to it and would be wrong the moment a supplier pays
 * ahead deliberately.
 *
 * ## What it will not do
 *
 * Divide the payment. `invoice_total_amount` is the provider's total for the
 * invoice, and nothing here sums those or presents them as the amount applied —
 * an invoice total equals the applied portion only by coincidence, and a screen
 * that adds two of them into a payment amount is wrong on every partial
 * payment, credit or adjustment.
 */
final readonly class ProviderBillingInvoiceContext
{
    /** Due before the month the cost was recorded in — an older, unpaid bill. */
    public const PERIOD_PREVIOUS = 'previous';

    /** Due in the same month the payment was recorded. */
    public const PERIOD_CURRENT = 'current';

    /** Due after it. Paying ahead is ordinary and is not an anomaly. */
    public const PERIOD_LATER = 'later';

    /**
     * Every entry's invoices in one query.
     *
     * @param  list<ProviderBillingEntry>  $entries
     * @return array<int,array<string,mixed>> keyed by entry id
     */
    public function forMany(array $entries): array
    {
        if ($entries === []) {
            return [];
        }

        $ids = array_map(static fn (ProviderBillingEntry $e): int => (int) $e->id, $entries);

        $grouped = ProviderBillingEntryInvoice::query()
            ->whereIn('provider_billing_entry_id', $ids)
            ->orderBy('invoice_due_at')
            ->orderBy('invoice_number')
            ->get()
            ->groupBy('provider_billing_entry_id');

        $context = [];
        foreach ($entries as $entry) {
            $id = (int) $entry->id;
            $rows = $grouped->get($id);
            $context[$id] = $this->shape($entry, $rows === null ? [] : $rows->all());
        }

        return $context;
    }

    /**
     * @param  list<ProviderBillingEntryInvoice>  $invoices
     * @return array<string,mixed>
     */
    private function shape(ProviderBillingEntry $entry, array $invoices): array
    {
        $month = (string) $entry->billing_month;

        $shaped = array_map(fn (ProviderBillingEntryInvoice $invoice): array => [
            'number' => $invoice->invoice_number,
            // The invoice's OWN due date. Complete — year, month and day — so
            // no consumer can render an October invoice as a September one.
            'due_date' => $invoice->invoice_due_at?->toDateString(),
            'period' => $this->period($invoice, $month),
            // The provider's total for the invoice, never a share of the
            // payment. Named so a reader is not tempted to add them up.
            'invoice_total' => $invoice->invoice_total_amount,
            'currency' => $invoice->invoice_currency,
        ], $invoices);

        $dates = array_values(array_unique(array_filter(
            array_column($shaped, 'due_date'),
            static fn (?string $d): bool => $d !== null,
        )));

        return [
            'invoice_attribution' => $entry->invoice_attribution_state
                ?? ProviderBillingEntry::ATTRIBUTION_LEGACY,
            /*
             * WHY, for an operator reading the table.
             *
             * A machine-readable reason from a fixed allow-list — the SPA maps
             * it to Arabic, so the internal English never reaches a screen. It
             * is here because "غير مرتبطة" alone sent people to the database to
             * find out whether the provider was slow or the row was broken.
             */
            'invoice_attribution_note' => $entry->invoice_attribution_note,
            'invoices' => $shaped,
            'invoice_count' => count($shaped),
            /*
             * The flag the day view branches on.
             *
             * Read from the shaped rows rather than the denormalised column so
             * the two cannot drift: if they ever disagree, the invoices
             * themselves are the ones that are true.
             */
            'has_multiple_invoice_dates' => count($dates) > 1,
        ];
    }

    private function period(ProviderBillingEntryInvoice $invoice, string $billingMonth): ?string
    {
        $due = $invoice->invoice_due_at;
        if ($due === null || $billingMonth === '') {
            // No date, no claim. A period asserted without one would be a guess
            // presented in the same words as a fact.
            return null;
        }

        // Compared as `YYYY-MM` strings, which order correctly and need no
        // timezone: both sides are already calendar values.
        $invoiceMonth = $due->format('Y-m');

        return match (true) {
            $invoiceMonth < $billingMonth => self::PERIOD_PREVIOUS,
            $invoiceMonth > $billingMonth => self::PERIOD_LATER,
            default => self::PERIOD_CURRENT,
        };
    }
}
