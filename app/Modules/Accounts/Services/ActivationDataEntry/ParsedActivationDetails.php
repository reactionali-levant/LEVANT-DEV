<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\ActivationDataEntry;

use App\Modules\Accounts\Enums\ServiceStatus;
use DateTimeImmutable;

/**
 * One provider block, read and validated, and nothing else.
 *
 * Constructed only by `StructuredBlockParser`, which means holding one is proof
 * that every recognised field was present exactly once and that the date and the
 * money were readable. Anything downstream can use the fields without
 * re-checking them.
 *
 * `financial_status` is deliberately not a property either. It used to carry the
 * whole `FINANCIAL_STATUS` line and was written onto the account, overwriting
 * LEVANT's own field — a `مجاني` account became billable on the next invoice
 * because a provider block said `130`. The line's amount is `financialValue`;
 * the field itself is not the provider's to set.
 *
 * The raw block is deliberately not a property. It is the one thing that must
 * not travel — it carries a customer's name and the provider's identifiers, and
 * a value object that held it would end up in an exception trace, a log line or
 * an audit payload without anybody deciding to put it there.
 */
final readonly class ParsedActivationDetails
{
    public function __construct(
        public string $accountId,
        public string $accountName,
        public string $deviceKit,
        public string $deviceSerial,
        public string $deviceUt,
        public FinancialValue $financialValue,
        public ServiceStatus $serviceStatus,
        public DateTimeImmutable $dueDate,
        public string $billing,
        public string $kunya,
    ) {}

    /**
     * The recognised keys this block actually changed, for the audit trail.
     *
     * Key names only — never the values. Which fields an actor touched is what
     * a reviewer needs; what a customer's serial number is, is not, and putting
     * it in a second store is how it outlives the account row.
     *
     * @return list<string>
     */
    public function changedFieldKeys(): array
    {
        return StructuredBlockParser::RECOGNIZED;
    }
}
