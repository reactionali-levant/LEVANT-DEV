<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\ProviderBilling\Invoicing;

/**
 * What changed in a period since its last invoice.
 *
 * ## Four outcomes, because Finance acts differently on each
 *
 * A NEW row is a late supplier payment that belongs to a period already
 * invoiced. A REMOVED one was corrected away or deleted. BILLING CHANGED is a
 * conversation with the supplier about money. MASTER DATA CHANGED is an
 * ownership question for whoever moved the device — the money did not move.
 *
 * Collapsing these into "something changed" is precisely what two separate
 * fingerprints exist to prevent, so this keeps them apart: a row whose billing
 * hash moved is reported as a billing change and NOT as a master change, and
 * vice versa. A row where both moved is reported in both lists and counted
 * once.
 *
 * ## Empty means REUSE, and that is load-bearing
 *
 * An empty diff tells the coordinator to hand back the existing artifact and
 * create no revision. Two people pressing Generate a second apart must not
 * manufacture a Rev 2 whose contents equal Rev 1 — a second identical financial
 * document is the outcome the revision model exists to avoid — so `isEmpty()`
 * is a decision, not a convenience.
 */
final readonly class InvoiceDiff
{
    /**
     * @param  list<int>  $newEntryIds
     * @param  list<int>  $removedEntryIds
     * @param  list<int>  $billingChangedEntryIds
     * @param  list<int>  $masterDataChangedEntryIds
     */
    private function __construct(
        public array $newEntryIds,
        public array $removedEntryIds,
        public array $billingChangedEntryIds,
        public array $masterDataChangedEntryIds,
    ) {}

    public static function between(
        InvoiceRowFingerprints $previous,
        InvoiceRowFingerprints $current,
    ): self {
        $new = [];
        $billingChanged = [];
        $masterChanged = [];

        foreach ($current->entryIds() as $entryId) {
            if (! $previous->has($entryId)) {
                $new[] = $entryId;

                continue;
            }

            // Compared independently on purpose. An `if/elseif` here would
            // report only the first side that moved and silently hide the
            // other, which is the flattening the two hashes exist to avoid.
            if ($current->billing($entryId) !== $previous->billing($entryId)) {
                $billingChanged[] = $entryId;
            }
            if ($current->master($entryId) !== $previous->master($entryId)) {
                $masterChanged[] = $entryId;
            }
        }

        $removed = [];
        foreach ($previous->entryIds() as $entryId) {
            if (! $current->has($entryId)) {
                $removed[] = $entryId;
            }
        }

        return new self($new, $removed, $billingChanged, $masterChanged);
    }

    public function isEmpty(): bool
    {
        return $this->totalChanges() === 0;
    }

    /**
     * How many ROWS moved, not how many facts about them did.
     *
     * A row whose billing and master hashes both changed is one row somebody
     * has to look at, not two — counting it twice would overstate the work and
     * make the number disagree with the list the operator is shown.
     */
    public function totalChanges(): int
    {
        $touched = array_unique(array_merge(
            $this->newEntryIds,
            $this->removedEntryIds,
            $this->billingChangedEntryIds,
            $this->masterDataChangedEntryIds,
        ));

        return count($touched);
    }
}
