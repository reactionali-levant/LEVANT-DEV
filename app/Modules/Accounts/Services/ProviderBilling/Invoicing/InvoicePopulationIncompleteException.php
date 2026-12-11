<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\ProviderBilling\Invoicing;

use RuntimeException;

/**
 * A supplier-ratio invoice export was refused as a whole.
 *
 * One or more NON-FREE rows could not be priced — no resolvable fixed plan, no
 * supplier baseline in force, no agreed sell, a negative supplier amount, or a
 * configuration account with no fixed supplier price. The owner's rule is that
 * such data stops the entire ZIP and names the accounts, rather than skipping a
 * row or billing it on a guessed price. Thrown inside the generator's
 * transaction, so nothing is written; the controller renders `$rejections`.
 */
final class InvoicePopulationIncompleteException extends RuntimeException
{
    /** @param list<array{entryId:int,accountNumber:?string,reason:string}> $rejections */
    public function __construct(public readonly array $rejections)
    {
        parent::__construct('invoice_population_incomplete');
    }
}
