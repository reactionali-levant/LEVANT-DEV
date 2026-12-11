<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\ProviderBilling\Invoicing;

use App\Modules\Accounts\Models\ProviderBillingInvoiceBatch;

/**
 * What a generation request produced.
 *
 * `created` false means the live data was canonically identical to the latest
 * revision and that revision was handed back unchanged. It is the answer to
 * "two people pressed Generate a second apart" and to "nothing has happened
 * since last week", and both must reuse rather than mint a second identical
 * financial document.
 *
 * `hasPreviousRevision` exists for the sentence the UI writes, not for the
 * decision. On a FIRST generation the diff legitimately reports every row as
 * new — that is how Rev 1 gets created — but rendering that as «إضافات متأخرة
 * منذ آخر فاتورة» would announce seven hundred late additions to an invoice
 * that has never existed. "No previous batch" and "new rows since the previous
 * batch" are different states and only this flag tells them apart. Nothing is
 * persisted for it: it is `$latest !== null` at the moment the decision was
 * made, under the lock.
 */
final readonly class InvoiceGenerationResult
{
    public function __construct(
        public ProviderBillingInvoiceBatch $batch,
        public InvoiceDiff $diff,
        public bool $created,
        public bool $hasPreviousRevision,
    ) {}
}
