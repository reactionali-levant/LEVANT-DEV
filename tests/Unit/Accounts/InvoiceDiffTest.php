<?php

declare(strict_types=1);

namespace Tests\Unit\Accounts;

use App\Modules\Accounts\Services\ProviderBilling\Invoicing\InvoiceDiff;
use App\Modules\Accounts\Services\ProviderBilling\Invoicing\InvoiceRowFingerprints;
use PHPUnit\Framework\TestCase;

/**
 * What changed in a period since its last invoice.
 *
 * ## Four outcomes, and why they are not one
 *
 * Finance acts differently on each. A NEW entry is a late supplier payment that
 * belongs to a period already invoiced. A REMOVED one was corrected away or
 * deleted. BILLING CHANGED is a conversation with the supplier about money.
 * MASTER DATA CHANGED is an ownership question for whoever moved the device —
 * the money did not move at all.
 *
 * Collapsing these into "something changed" is what the two separate
 * fingerprints exist to prevent, so the diff must actually keep them apart
 * rather than merely receive two hashes and OR them together.
 *
 * ## Empty means reuse
 *
 * If nothing changed, the caller reuses the existing artifact and creates NO
 * revision. Two Finance users pressing Generate a second apart must not
 * manufacture a Rev 2 whose contents equal Rev 1 — so "is this diff empty" is a
 * load-bearing question and gets its own assertions.
 */
final class InvoiceDiffTest extends TestCase
{
    /** @param array<int,array{0:string,1:string}> $rows entryId => [billing, master] */
    private static function prints(array $rows): InvoiceRowFingerprints
    {
        $out = [];
        foreach ($rows as $entryId => [$billing, $master]) {
            $out[$entryId] = ['billing' => $billing, 'master' => $master];
        }

        return new InvoiceRowFingerprints($out);
    }

    // ---- no change -----------------------------------------------------------

    public function test_identical_sides_produce_an_empty_diff(): void
    {
        $same = self::prints([1 => ['b1', 'm1'], 2 => ['b2', 'm2']]);

        $diff = InvoiceDiff::between($same, $same);

        $this->assertTrue($diff->isEmpty());
        $this->assertSame(0, $diff->totalChanges());
        $this->assertSame([], $diff->newEntryIds);
        $this->assertSame([], $diff->removedEntryIds);
        $this->assertSame([], $diff->billingChangedEntryIds);
        $this->assertSame([], $diff->masterDataChangedEntryIds);
    }

    public function test_an_empty_period_against_an_empty_batch_is_not_a_change(): void
    {
        $diff = InvoiceDiff::between(self::prints([]), self::prints([]));

        $this->assertTrue($diff->isEmpty());
    }

    // ---- the four outcomes ---------------------------------------------------

    public function test_an_entry_present_now_and_absent_before_is_new(): void
    {
        $diff = InvoiceDiff::between(
            previous: self::prints([1 => ['b1', 'm1']]),
            current: self::prints([1 => ['b1', 'm1'], 2 => ['b2', 'm2']]),
        );

        $this->assertSame([2], $diff->newEntryIds);
        $this->assertFalse($diff->isEmpty());
        $this->assertSame(1, $diff->totalChanges());
    }

    public function test_an_entry_absent_now_and_present_before_is_removed(): void
    {
        $diff = InvoiceDiff::between(
            previous: self::prints([1 => ['b1', 'm1'], 2 => ['b2', 'm2']]),
            current: self::prints([1 => ['b1', 'm1']]),
        );

        $this->assertSame([2], $diff->removedEntryIds);
        $this->assertSame(1, $diff->totalChanges());
    }

    public function test_a_moved_billing_hash_is_a_billing_change_only(): void
    {
        $diff = InvoiceDiff::between(
            previous: self::prints([1 => ['before', 'm1']]),
            current: self::prints([1 => ['after', 'm1']]),
        );

        $this->assertSame([1], $diff->billingChangedEntryIds);
        // The whole point of two hashes: this must NOT also report as a
        // master-data change, or Finance cannot tell who to ask about it.
        $this->assertSame([], $diff->masterDataChangedEntryIds);
    }

    public function test_a_moved_master_hash_is_a_master_change_only(): void
    {
        $diff = InvoiceDiff::between(
            previous: self::prints([1 => ['b1', 'before']]),
            current: self::prints([1 => ['b1', 'after']]),
        );

        $this->assertSame([1], $diff->masterDataChangedEntryIds);
        $this->assertSame([], $diff->billingChangedEntryIds);
    }

    public function test_both_hashes_moving_reports_both_sides(): void
    {
        // A supplier correction on a device that also moved classification.
        // Reporting only one would hide half of what happened.
        $diff = InvoiceDiff::between(
            previous: self::prints([1 => ['b-before', 'm-before']]),
            current: self::prints([1 => ['b-after', 'm-after']]),
        );

        $this->assertSame([1], $diff->billingChangedEntryIds);
        $this->assertSame([1], $diff->masterDataChangedEntryIds);
        // Counted once as a changed row, not twice.
        $this->assertSame(1, $diff->totalChanges());
    }

    // ---- the late-entry story ------------------------------------------------

    /**
     * The scenario the whole feature exists for.
     *
     * 1-15 was invoiced with A, B, C. A day-15 payment D is registered later.
     * D must read as NEW for 1-15 — not as a change to anything, and never as
     * belonging to 16-EOM.
     */
    public function test_a_late_entry_reads_as_exactly_one_new_row(): void
    {
        $diff = InvoiceDiff::between(
            previous: self::prints([1 => ['b1', 'm1'], 2 => ['b2', 'm2'], 3 => ['b3', 'm3']]),
            current: self::prints([1 => ['b1', 'm1'], 2 => ['b2', 'm2'], 3 => ['b3', 'm3'], 4 => ['b4', 'm4']]),
        );

        $this->assertSame([4], $diff->newEntryIds);
        $this->assertSame([], $diff->removedEntryIds);
        $this->assertSame([], $diff->billingChangedEntryIds);
        $this->assertSame([], $diff->masterDataChangedEntryIds);
        $this->assertSame(1, $diff->totalChanges());
    }

    public function test_the_first_ever_generation_reports_every_row_as_new(): void
    {
        // No previous batch. Everything is new, and that is not an error state.
        $diff = InvoiceDiff::between(
            previous: self::prints([]),
            current: self::prints([1 => ['b1', 'm1'], 2 => ['b2', 'm2']]),
        );

        $this->assertSame([1, 2], $diff->newEntryIds);
        $this->assertSame(2, $diff->totalChanges());
    }

    // ---- shape ---------------------------------------------------------------

    public function test_ids_are_reported_in_a_stable_order(): void
    {
        // A diff shown to a person must not reorder itself between reads.
        $diff = InvoiceDiff::between(
            previous: self::prints([]),
            current: self::prints([9 => ['b', 'm'], 3 => ['b', 'm'], 7 => ['b', 'm']]),
        );

        $this->assertSame([3, 7, 9], $diff->newEntryIds);
    }

    public function test_every_category_is_counted_in_the_total(): void
    {
        $diff = InvoiceDiff::between(
            previous: self::prints([1 => ['b1', 'm1'], 2 => ['b2', 'm2'], 3 => ['b3', 'm3']]),
            current: self::prints([1 => ['b1-x', 'm1'], 3 => ['b3', 'm3-x'], 4 => ['b4', 'm4']]),
        );

        $this->assertSame([4], $diff->newEntryIds);
        $this->assertSame([2], $diff->removedEntryIds);
        $this->assertSame([1], $diff->billingChangedEntryIds);
        $this->assertSame([3], $diff->masterDataChangedEntryIds);
        // 4 distinct rows moved: one new, one removed, one billing, one master.
        $this->assertSame(4, $diff->totalChanges());
    }
}
