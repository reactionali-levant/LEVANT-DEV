<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\ProviderBilling\Invoicing;

/**
 * The rows an invoice period contains, plus the count that must be shown rather
 * than inferred.
 *
 * `unclassifiedCount` is rows whose account could not be resolved, or whose
 * account has no classification. They ARE in a file — غير_مصنف — and the count
 * exists so nobody has to open the ZIP to discover money with no owner.
 *
 * There is no `undatedCount` here. An entry with no `paid_on` belongs to no
 * period, so counting it as part of one is a category error; the live,
 * ledger-wide figure is `InvoicePopulation::globalUndatedCount()` and it is a
 * data-quality warning rather than a property of period A or B.
 */
final readonly class InvoicePopulationResult
{
    /**
     * @param  list<InvoiceRow>  $rows
     * @param  list<array{entryId:int,accountNumber:?string,reason:string}>  $rejections  non-free rows a
     *                                                                                    supplier-ratio export could not price; a non-empty list refuses the whole ZIP (the
     *                                                                                    generator never builds a file from a partial population).
     */
    public function __construct(
        public array $rows,
        public int $unclassifiedCount,
        public array $rejections = [],
    ) {}

    public function fingerprints(): InvoiceRowFingerprints
    {
        $map = [];
        foreach ($this->rows as $row) {
            $map[(int) $row->entry->id] = [
                'billing' => $row->billingFingerprint,
                'master' => $row->masterDataFingerprint,
            ];
        }

        return new InvoiceRowFingerprints($map);
    }
}
