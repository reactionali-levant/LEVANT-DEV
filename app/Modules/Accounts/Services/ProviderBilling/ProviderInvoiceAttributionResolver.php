<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\ProviderBilling;

use App\Modules\Accounts\ValueObjects\ProviderTimestamp;
use Carbon\CarbonImmutable;

/**
 * Which Starlink invoice a supplier payment settled — decided by the server.
 *
 * ## The split, and why the server checks anything
 *
 * Only the extension can reach Starlink, so it does the discovery: find the
 * payment by its public id, page through the invoice history, match the applied
 * numbers. It then arrives holding a payment and some invoices and says they
 * belong together.
 *
 * That claim gets verified here, because it is permanent financial attribution
 * and the alternative is trusting a browser extension about which invoice a
 * payment paid. The check that carries the weight is one line: an invoice must
 * appear in the PAYMENT's own `appliedInvoiceNumbers`. That array is Starlink's
 * statement of what the charge settled, it travels in the same snapshot, and a
 * submission cannot widen it.
 *
 * ## Nothing is inferred, ever
 *
 * Not by amount — the evidence holds three `Captured` payments of exactly 95
 * EUR on one account, so amount similarity identifies nothing. Not by date
 * proximity, not by billing month, not by "the newest invoice", not by "the
 * only one left". Where the exact identifiers do not line up, the answer is a
 * state that says so and no invoice rows at all.
 *
 * ## The states, and which are failures
 *
 * Only `conflict` is. `pending` is the ordinary case where Starlink has not yet
 * published the link — observed to take a short while after the charge — and
 * `unavailable` covers a payment that never succeeded or was never identified.
 * None of them refuse the money: the supplier really did pay, the ledger records
 * that, and attribution is enrichment on top. A design that dropped a payment
 * because the provider was a minute behind would trade a small unknown for a
 * missing financial record.
 */
final readonly class ProviderInvoiceAttributionResolver
{
    /** The only payment status that settles anything. Compared exactly. */
    public const CAPTURED = 'Captured';

    /**
     * The diagnostic reasons the extension may report.
     *
     * An ALLOW-LIST, and that is the whole point: the note is the only thing a
     * client contributes to this row, so it is matched against a fixed set
     * rather than stored as whatever arrived. An unrecognised value is dropped,
     * not persisted — a free-text field written by a browser extension and read
     * back by finance is a channel, not a diagnostic.
     *
     * The STATE is never taken from here. It is derived from the evidence
     * below, exactly as before.
     *
     * @var list<string>
     */
    public const CLIENT_NOTES = [
        // Nothing on the account yet, or no usable payment row.
        'no_payment_history',
        // The newest row on the account is not Captured — the payment either
        // failed or has not propagated. The walk deliberately does not step
        // past it to an older Captured row.
        'current_payment_not_captured',
        // The newest Captured row is too old to be the payment just made.
        'current_payment_stale',
        // Walked every page of payment history; the id was not there.
        'payment_not_in_paginated_history',
        // Stopped by the page ceiling rather than by the provider.
        'payment_page_ceiling_reached',
        // The payment is known; Starlink had not published its invoices.
        'applied_invoices_still_empty',
        // The extension could not run at all.
        'attribution_unavailable',
    ];

    /**
     * @param  array<string,mixed>|null  $payment  the provider's payment snapshot
     * @param  list<array<string,mixed>>  $invoices  the invoice snapshots the extension resolved
     * @param  string  $acc  the ACC this capture was made against
     */
    public function resolve(
        ?array $payment,
        array $invoices,
        string $acc,
        ?string $clientNote = null,
    ): InvoiceAttribution {
        $reported = $this->clientNote($clientNote);

        $publicId = $this->text($payment['publicId'] ?? null);
        if ($payment === null || $publicId === null) {
            /*
             * Nothing to come back for later, so this is not `pending`:
             * promising a resolution that can never arrive is worse than saying
             * plainly that there is none.
             *
             * The reason comes from the extension when it offered a recognised
             * one, because the server cannot tell "not propagated yet" from
             * "not on the page we read" — it received nothing either way. That
             * blind spot is what this argument closes.
             */
            return InvoiceAttribution::unavailable($reported ?? 'no provider payment reference');
        }

        if ($this->text($payment['status'] ?? null) !== self::CAPTURED) {
            return InvoiceAttribution::unavailable('provider payment status is not Captured');
        }

        /*
         * The day the provider took the money.
         *
         * Read only past the two gates above, so it is never taken off a
         * payment that was not identified or did not succeed — a `Failed`
         * charge has a `paymentDate` too, and filing money on the day nothing
         * happened is worse than falling back to the capture instant.
         */
        $paidAt = $this->parse($payment['paymentDate'] ?? null);

        $applied = $this->appliedNumbers($payment);
        if ($applied === []) {
            return InvoiceAttribution::pending($paidAt, $publicId, 'provider has not published applied invoices yet');
        }

        $submitted = [];
        foreach ($invoices as $raw) {
            if (! is_array($raw)) {
                continue;
            }
            $number = $this->text($raw['payableEntityReferenceId'] ?? $raw['invoice_number'] ?? null);
            if ($number === null) {
                continue;
            }

            /*
             * The trust boundary. An invoice the payment does not name is
             * refused however it arrived — a mistaken extension and a tampered
             * request produce the same submission, and neither may write an
             * attribution.
             */
            if (! in_array($number, $applied, true)) {
                return InvoiceAttribution::conflict(
                    'submitted invoice is not in the payment applied list', $paidAt, $publicId,
                );
            }

            $invoiceAcc = $this->text($raw['accountNumber'] ?? $raw['account_number_snapshot'] ?? null);
            if ($invoiceAcc !== null && $invoiceAcc !== $acc) {
                // Never resolved by preferring one of the two. Both are exact
                // provider values, so a disagreement means something upstream
                // is wrong and a person has to look.
                return InvoiceAttribution::conflict(InvoiceAttribution::NOTE_FOREIGN_INVOICE, $paidAt, $publicId);
            }

            // Later duplicates collapse rather than erroring: a provider list
            // repeating an entry, or a retried submission, is not a second
            // invoice.
            $submitted[$number] = $this->normalize($number, $raw, $invoiceAcc);
        }

        if ($submitted === []) {
            return InvoiceAttribution::pending($paidAt, $publicId, 'applied invoices not resolved yet');
        }

        if (count($submitted) !== count($applied)) {
            /*
             * Some but not all.
             *
             * Attaching the half that arrived would show a $190 payment beside
             * one $95 invoice, which reads as a payment that settled $95. The
             * whole set resolves or none of it does, and the row stays
             * enrichable.
             */
            return InvoiceAttribution::pending($paidAt, $publicId, 'only part of the applied invoice set resolved');
        }

        $unverified = array_filter($submitted, fn (array $i): bool => $i['account_number_snapshot'] === null);

        return InvoiceAttribution::attributed(
            array_values($submitted),
            $paidAt,
            $publicId,
            $unverified === [] ? '' : InvoiceAttribution::NOTE_ACC_NOT_STATED,
        );
    }

    /**
     * The payment's own list of what it settled, de-duplicated.
     *
     * @param  array<string,mixed>  $payment
     * @return list<string>
     */
    private function appliedNumbers(array $payment): array
    {
        $raw = $payment['appliedInvoiceNumbers'] ?? null;
        if (! is_array($raw)) {
            return [];
        }

        $numbers = [];
        foreach ($raw as $candidate) {
            $number = $this->text($candidate);
            if ($number !== null) {
                $numbers[$number] = true;
            }
        }

        return array_keys($numbers);
    }

    /**
     * Provider field names in, column names out.
     *
     * An allow-list by construction: the returned array is built key by key, so
     * a field the provider adds tomorrow — or one a caller invents — cannot
     * reach a column. In particular nothing here produces a per-invoice payment
     * amount, because Starlink publishes invoice TOTALS and a total is only the
     * applied portion by coincidence.
     *
     * @param  array<string,mixed>  $raw
     * @return array<string,mixed>
     */
    private function normalize(string $number, array $raw, ?string $acc): array
    {
        return [
            'invoice_number' => $number,
            'account_number_snapshot' => $acc,
            'invoice_created_at' => $this->timestamp($raw['payableEntityCreatedDate'] ?? null),
            // The authoritative due date, and the entire point of the feature:
            // the invoice's own, never an account's `nextDueDate`.
            'invoice_due_at' => $this->date($raw['paymentDueDate'] ?? null),
            'invoice_total_amount' => $this->amount($raw['totalAmount'] ?? null),
            'invoice_currency' => $this->currency($raw['isoCurrencyCode'] ?? null),
            'invoice_type_raw' => $this->integer($raw['payableEntityType'] ?? null),
            'invoice_status_raw' => $this->integer($raw['payableEntityStatus'] ?? null),
        ];
    }

    /** The reported reason, if it is one this server recognises. */
    private function clientNote(?string $raw): ?string
    {
        $note = $this->text($raw);

        return $note !== null && in_array($note, self::CLIENT_NOTES, true) ? $note : null;
    }

    private function text(mixed $raw): ?string
    {
        if (! is_string($raw)) {
            return null;
        }
        $trimmed = trim($raw);

        return $trimmed === '' ? null : mb_substr($trimmed, 0, 128);
    }

    /** `YYYY-MM-DD`, or null. A date the provider did not give is not invented. */
    private function date(mixed $raw): ?string
    {
        return $this->parse($raw)?->toDateString();
    }

    private function timestamp(mixed $raw): ?string
    {
        return $this->parse($raw)?->toDateTimeString();
    }

    /** Starlink's explicit rule: a stated zone is respected, none means UTC. */
    private function parse(mixed $raw): ?CarbonImmutable
    {
        return ProviderTimestamp::parse($raw);
    }

    /** Two decimal places as a string. Never a float — this reaches a column. */
    private function amount(mixed $raw): ?string
    {
        if (is_int($raw) || is_float($raw)) {
            $raw = (string) $raw;
        }
        if (! is_string($raw) || preg_match('/^-?\d{1,12}(\.\d{1,2})?$/', trim($raw)) !== 1) {
            return null;
        }

        return number_format((float) trim($raw), 2, '.', '');
    }

    private function currency(mixed $raw): ?string
    {
        return is_string($raw) && preg_match('/^[A-Za-z]{3}$/', $raw) === 1
            ? strtoupper($raw)
            : null;
    }

    private function integer(mixed $raw): ?int
    {
        return is_int($raw) ? $raw : (is_string($raw) && ctype_digit($raw) ? (int) $raw : null);
    }
}
