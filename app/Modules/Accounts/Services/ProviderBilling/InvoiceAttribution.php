<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\ProviderBilling;

use App\Modules\Accounts\Models\ProviderBillingEntry;
use Carbon\CarbonImmutable;

/**
 * What the server concluded about which invoice a payment settled.
 *
 * The invoice rows are already validated and normalised — column names, not
 * provider field names — so the writer stores them without deciding anything
 * further. `invoices` is empty for every state except `attributed`, including
 * `conflict`: a contradicted submission attaches nothing, because attaching the
 * part that agreed would present a disputed attribution as a partial one.
 */
final readonly class InvoiceAttribution
{
    /**
     * An applied invoice names an account other than the captured one.
     *
     * Named rather than typed twice because a second writer now produces this
     * exact state: a full correction that moves the ACC creates the same
     * contradiction after the fact, and it can also UNDO it when the ACC is
     * corrected back. That reversal recognises its own conflicts by this note,
     * so the two spellings have to be one string — a drifted literal would
     * leave a row permanently in review with nothing contradicting it.
     */
    public const NOTE_FOREIGN_INVOICE = 'invoice belongs to a different account';

    /** Attributed, but at least one invoice did not state an account at all. */
    public const NOTE_ACC_NOT_STATED = 'invoice acc not stated by provider';

    /**
     * @param  list<array<string,mixed>>  $invoices
     * @param  CarbonImmutable|null  $paidAt  when the PROVIDER took the payment
     */
    private function __construct(
        public string $state,
        public array $invoices,
        public string $note,
        public ?CarbonImmutable $paidAt = null,
        /** The provider payment this row is joined to, once verified. */
        public ?string $paymentPublicId = null,
    ) {}

    /**
     * `paidAt` is set whenever the payment ITSELF was verified — identified by
     * public id and `Captured` — which includes `pending` and `conflict`.
     *
     * Those two states are about the INVOICE link. The payment happened, on a
     * day the provider stated, and that day is what the supplier's daily
     * invoice is grouped by. Withholding it because the invoices are late or
     * disputed would file real money on the day an employee happened to type
     * it in.
     *
     * `unavailable` is the exception and carries none: there was no `Captured`
     * payment to take a date from.
     *
     * @param  list<array<string,mixed>>  $invoices
     */
    public static function attributed(
        array $invoices,
        ?CarbonImmutable $paidAt,
        ?string $publicId,
        string $note = '',
    ): self {
        return new self(ProviderBillingEntry::ATTRIBUTION_ATTRIBUTED, $invoices, $note, $paidAt, $publicId);
    }

    public static function pending(?CarbonImmutable $paidAt, ?string $publicId, string $note = ''): self
    {
        return new self(ProviderBillingEntry::ATTRIBUTION_PENDING, [], $note, $paidAt, $publicId);
    }

    public static function unavailable(string $note = ''): self
    {
        return new self(ProviderBillingEntry::ATTRIBUTION_UNAVAILABLE, [], $note);
    }

    public static function conflict(string $note, ?CarbonImmutable $paidAt = null, ?string $publicId = null): self
    {
        return new self(ProviderBillingEntry::ATTRIBUTION_CONFLICT, [], $note, $paidAt, $publicId);
    }
}
