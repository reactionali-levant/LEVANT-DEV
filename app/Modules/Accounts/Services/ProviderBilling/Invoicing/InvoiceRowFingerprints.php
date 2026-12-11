<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\ProviderBilling\Invoicing;

/**
 * The two fingerprints of every row in a period, keyed by entry id.
 *
 * A named type rather than a bare array because it is passed in pairs —
 * `between($previous, $current)` — and two arrays of the same shape in one
 * signature is exactly where an argument-order mistake hides silently.
 */
final readonly class InvoiceRowFingerprints
{
    /** @param array<int,array{billing:string,master:string}> $rows */
    public function __construct(public array $rows) {}

    /** @return list<int> */
    public function entryIds(): array
    {
        $ids = array_map('intval', array_keys($this->rows));
        sort($ids);

        return $ids;
    }

    public function has(int $entryId): bool
    {
        return array_key_exists($entryId, $this->rows);
    }

    public function billing(int $entryId): ?string
    {
        return $this->rows[$entryId]['billing'] ?? null;
    }

    public function master(int $entryId): ?string
    {
        return $this->rows[$entryId]['master'] ?? null;
    }
}
