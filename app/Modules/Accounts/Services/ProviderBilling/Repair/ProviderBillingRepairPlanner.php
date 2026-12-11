<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\ProviderBilling\Repair;

use App\Modules\Accounts\Models\ProviderBillingEntry;
use App\Modules\Accounts\Services\ProviderBilling\ProviderInvoiceAttributionResolver;
use App\Modules\Accounts\ValueObjects\ProviderBillingBusinessTime;
use App\Modules\Accounts\ValueObjects\ProviderTimestamp;
use Carbon\CarbonImmutable;

/**
 * Whether a legacy Provider Billing row can be repaired, and how.
 *
 * ## What history left us
 *
 * The old supplier extension sent `acc`, `amount_usd`, `due_date`,
 * `provider_billing_email`, `provider_subject_id`, `provider_currency`,
 * `operation_type` and a note. It never sent a payment id, a processor charge
 * id, a provider amount or a payment timestamp — verified by reading every
 * revision of `content.js`, not assumed.
 *
 * So both exact keys are NULL on every legacy row, and `due_date` is no help
 * either: it holds the account's `nextDueDate`, which names the invoice that
 * was NOT paid.
 *
 * ## Identity is uniqueness
 *
 * A payment is identified when, inside ONE ACC's own history, exactly one
 * `Captured` payment sits in the window ending at `recorded_at` and is not
 * already claimed by another entry. The "exactly one" IS the identity. The
 * window only bounds the search, and the ACC scope is what makes the window
 * small enough to be decisive.
 *
 * Amount is deliberately not part of the rule, and not used as a tie-break
 * either:
 *
 *  - the evidence shows one account holding three `Captured` payments of
 *    exactly 95 EUR, so amount distinguishes nothing where it matters most;
 *  - `amount_usd` is the whole-dollar cost the supplier typed, not the
 *    provider's charge. They are different quantities, possibly in different
 *    currencies, and `provider_amount` was never captured. Comparing them
 *    would manufacture confidence rather than measure it.
 *
 * Nor is proximity in time. Two candidates means two payments this row could
 * be; that is the absence of an answer, not a tie, and the row is left exactly
 * as it was.
 *
 * ## Nothing is half-written
 *
 * Every refusal returns values-free. A row that cannot be proven keeps
 * `legacy`, which means "old and not yet proven" — deliberately not
 * `unavailable`, which would assert that no attribution exists rather than
 * that this tool could not find one.
 */
final readonly class ProviderBillingRepairPlanner
{
    /**
     * How far back of `recorded_at` a candidate payment may sit.
     *
     * The supplier captures from the Starlink page moments after paying, so
     * this is generous. It is not a matching rule — widening it only enlarges
     * the candidate set, which makes AMBIGUOUS more likely rather than a wrong
     * repair.
     */
    private const LOOKBACK_DAYS = 7;

    /**
     * How far AFTER `recorded_at` a candidate may sit.
     *
     * You cannot record a payment before making it, so this is nominally zero.
     * The tolerance absorbs clock and timezone skew between the provider's
     * stamp — which arrives with and without an offset depending on the
     * endpoint — and our own.
     */
    private const FORWARD_TOLERANCE_HOURS = 12;

    /**
     * @param  array<string,mixed>  $snapshot  this ACC's provider history: {payments, invoices}
     * @param  list<string>  $claimedPublicIds  payments another entry already records
     */
    public function plan(ProviderBillingEntry $entry, array $snapshot, array $claimedPublicIds = []): RepairDecision
    {
        $payments = $this->rows($snapshot, 'payments');
        $invoices = $this->rows($snapshot, 'invoices');
        $acc = (string) $entry->acc_snapshot;

        $stored = $this->text($entry->provider_payment_public_id);
        if ($stored !== null) {
            return $this->planAlreadyAttributed($entry, $stored, $payments);
        }

        $recordedAt = $entry->recorded_at === null
            ? null
            : CarbonImmutable::parse($entry->recorded_at);

        if ($recordedAt === null) {
            return RepairDecision::refused(
                RepairDecision::MANUAL_REVIEW, 'row has no recorded_at to bound a search with',
            );
        }

        $candidates = $this->candidates($payments, $recordedAt, $claimedPublicIds);

        if ($candidates === []) {
            return RepairDecision::refused(
                RepairDecision::PAYMENT_NOT_FOUND,
                'no unclaimed Captured payment for this ACC in the window',
            );
        }

        if (count($candidates) > 1) {
            /*
             * Reported with the count and nothing else.
             *
             * Naming the candidates in a report would invite somebody to pick
             * one by eye on exactly the evidence this refuses to use.
             */
            return RepairDecision::refused(
                RepairDecision::AMBIGUOUS,
                count($candidates).' Captured payments could be this row',
            );
        }

        return $this->planFrom($candidates[0], $invoices, $acc);
    }

    /**
     * A row that already names a payment is verified, never re-derived.
     *
     * @param  list<array<string,mixed>>  $payments
     */
    private function planAlreadyAttributed(
        ProviderBillingEntry $entry,
        string $stored,
        array $payments,
    ): RepairDecision {
        foreach ($payments as $payment) {
            if ($this->text($payment['publicId'] ?? null) === $stored) {
                return RepairDecision::refused(
                    RepairDecision::ALREADY_REPAIRED,
                    'row already records this provider payment',
                );
            }
        }

        /*
         * The provider no longer reports the payment this row claims.
         *
         * Overwriting it with whatever is there now would rewrite committed
         * financial attribution on the strength of a re-run. It stops instead
         * and a person decides.
         */
        return RepairDecision::refused(
            RepairDecision::CONFLICT,
            'stored provider payment is absent from the provider history',
        );
    }

    /**
     * @param  array<string,mixed>  $payment
     * @param  list<array<string,mixed>>  $invoices
     */
    private function planFrom(array $payment, array $invoices, string $acc): RepairDecision
    {
        $publicId = (string) $this->text($payment['publicId'] ?? null);
        $paidAt = $this->parse($payment['paymentDate'] ?? null);

        if ($paidAt === null) {
            return RepairDecision::refused(
                RepairDecision::MANUAL_REVIEW, 'candidate payment states no paymentDate',
            );
        }

        $applied = [];
        foreach ((array) ($payment['appliedInvoiceNumbers'] ?? []) as $raw) {
            $number = $this->text($raw);
            if ($number !== null) {
                $applied[$number] = true;
            }
        }

        if ($applied === []) {
            /*
             * The payment succeeded and Starlink published no invoice link for
             * it. Not repairable and not a defect — and specifically NOT turned
             * into `unavailable`, which would assert that no attribution exists
             * rather than that this pass could not prove one.
             */
            return RepairDecision::refused(
                RepairDecision::MANUAL_REVIEW, 'payment names no applied invoices',
            );
        }

        $matched = [];
        foreach ($invoices as $invoice) {
            $number = $this->text($invoice['payableEntityReferenceId'] ?? null);
            if ($number === null || ! isset($applied[$number]) || isset($matched[$number])) {
                continue;
            }

            $invoiceAcc = $this->text($invoice['accountNumber'] ?? null);
            if ($invoiceAcc !== null && $invoiceAcc !== $acc) {
                return RepairDecision::refused(
                    RepairDecision::CONFLICT, 'an applied invoice names a different account',
                );
            }

            $matched[$number] = $this->normalize($number, $invoice, $invoiceAcc);
        }

        if (count($matched) !== count($applied)) {
            // The same rule the live capture applies: the whole set resolves or
            // none of it does. A partial attribution reads as a complete one.
            return RepairDecision::refused(
                RepairDecision::INVOICE_NOT_FOUND,
                'the provider history did not yield every applied invoice',
            );
        }

        // The business calendar, so the day matches the one the operator
        // reconciles against — the same conversion a live capture does.
        $local = ProviderBillingBusinessTime::local($paidAt);

        $dueDates = array_values(array_unique(array_filter(
            array_column($matched, 'invoice_due_at'),
            static fn (?string $d): bool => $d !== null,
        )));
        sort($dueDates);

        return RepairDecision::repaired(
            $publicId,
            $paidAt,
            $local->toDateString(),
            $local->format('Y-m'),
            // The earliest of the real dates when several were settled, exactly
            // as a live capture stores it. Never an invented middle.
            $dueDates === [] ? null : $dueDates[0],
            array_values($matched),
        );
    }

    /**
     * Unclaimed `Captured` payments inside the window, in provider order.
     *
     * @param  list<array<string,mixed>>  $payments
     * @param  list<string>  $claimed
     * @return list<array<string,mixed>>
     */
    private function candidates(array $payments, CarbonImmutable $recordedAt, array $claimed): array
    {
        $earliest = $recordedAt->subDays(self::LOOKBACK_DAYS);
        $latest = $recordedAt->addHours(self::FORWARD_TOLERANCE_HOURS);
        $blocked = array_flip($claimed);

        $found = [];
        foreach ($payments as $payment) {
            if ($this->text($payment['status'] ?? null) !== ProviderInvoiceAttributionResolver::CAPTURED) {
                continue;
            }

            $publicId = $this->text($payment['publicId'] ?? null);
            if ($publicId === null || isset($blocked[$publicId])) {
                continue;
            }

            $paidAt = $this->parse($payment['paymentDate'] ?? null);
            if ($paidAt === null || $paidAt->lessThan($earliest) || $paidAt->greaterThan($latest)) {
                continue;
            }

            $found[] = $payment;
        }

        return $found;
    }

    /**
     * Provider field names in, column names out — the same allow-list shape the
     * live resolver produces, so a repaired row is indistinguishable from a
     * captured one.
     *
     * @param  array<string,mixed>  $raw
     * @return array<string,mixed>
     */
    private function normalize(string $number, array $raw, ?string $acc): array
    {
        return [
            'invoice_number' => $number,
            'account_number_snapshot' => $acc,
            'invoice_created_at' => $this->parse($raw['payableEntityCreatedDate'] ?? null)?->toDateTimeString(),
            'invoice_due_at' => $this->parse($raw['paymentDueDate'] ?? null)?->toDateString(),
            'invoice_total_amount' => $this->amount($raw['totalAmount'] ?? null),
            'invoice_currency' => $this->currency($raw['isoCurrencyCode'] ?? null),
            'invoice_type_raw' => is_int($raw['payableEntityType'] ?? null) ? $raw['payableEntityType'] : null,
            'invoice_status_raw' => is_int($raw['payableEntityStatus'] ?? null) ? $raw['payableEntityStatus'] : null,
        ];
    }

    /**
     * @param  array<string,mixed>  $snapshot
     * @return list<array<string,mixed>>
     */
    private function rows(array $snapshot, string $key): array
    {
        $rows = $snapshot[$key] ?? [];

        return is_array($rows)
            ? array_values(array_filter($rows, 'is_array'))
            : [];
    }

    private function text(mixed $raw): ?string
    {
        if (! is_string($raw)) {
            return null;
        }
        $trimmed = trim($raw);

        return $trimmed === '' ? null : mb_substr($trimmed, 0, 128);
    }

    /** The same explicit rule a live capture reads Starlink's timestamps by. */
    private function parse(mixed $raw): ?CarbonImmutable
    {
        return ProviderTimestamp::parse($raw);
    }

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
}
