<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\ProviderBilling\Repair;

use Carbon\CarbonImmutable;

/**
 * What a one-off repair pass concluded about one legacy row.
 *
 * Only `REPAIRED` carries values to write. Every other result carries a reason
 * and nothing else, because a repair tool that half-writes on partial evidence
 * is worse than one that writes nothing — the row would then look attributed
 * while resting on a guess nobody recorded making.
 */
final readonly class RepairDecision
{
    /** Exact attribution proven; the fields below may be written. */
    public const REPAIRED = 'repaired';

    /** Already carries this exact attribution. Nothing to do. */
    public const ALREADY_REPAIRED = 'already_repaired';

    /** More than one payment this row could be. Not a tie to break. */
    public const AMBIGUOUS = 'ambiguous';

    /** No candidate payment for this ACC in the window. */
    public const PAYMENT_NOT_FOUND = 'payment_not_found';

    /** The payment names invoices the history did not yield. */
    public const INVOICE_NOT_FOUND = 'invoice_not_found';

    /** Exact identifiers contradict each other, or contradict stored truth. */
    public const CONFLICT = 'conflict';

    /** Identified nothing, and a person should look. */
    public const MANUAL_REVIEW = 'manual_review';

    /** @param list<array<string,mixed>> $invoices */
    private function __construct(
        public string $result,
        public string $reason,
        public ?string $paymentPublicId = null,
        public ?CarbonImmutable $paidAt = null,
        public ?string $paidOn = null,
        public ?string $billingMonth = null,
        public ?string $dueDate = null,
        public array $invoices = [],
    ) {}

    /** @param list<array<string,mixed>> $invoices */
    public static function repaired(
        string $publicId,
        CarbonImmutable $paidAt,
        string $paidOn,
        string $billingMonth,
        ?string $dueDate,
        array $invoices,
    ): self {
        return new self(
            self::REPAIRED, 'exact attribution proven',
            $publicId, $paidAt, $paidOn, $billingMonth, $dueDate, $invoices,
        );
    }

    public static function refused(string $result, string $reason): self
    {
        return new self($result, $reason);
    }

    public function isRepairable(): bool
    {
        return $this->result === self::REPAIRED;
    }
}
