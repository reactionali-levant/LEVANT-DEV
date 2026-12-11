<?php

declare(strict_types=1);

namespace Tests\Feature\ProviderBilling;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\CommercialPlan;
use App\Modules\Accounts\Models\CommercialPlanPrice;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\ProviderBillingEntry;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\ProviderBilling\Invoicing\InvoicePopulation;
use App\Modules\Accounts\Services\ProviderBilling\Invoicing\InvoicePopulationResult;
use App\Modules\Accounts\Services\ProviderBilling\Invoicing\InvoiceRow;
use App\Modules\Accounts\ValueObjects\InvoiceFingerprint;
use App\Modules\Accounts\ValueObjects\InvoicePeriod;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Which rows an invoice is built from, and which are deliberately not.
 *
 * ## The source rule
 *
 * The population is `provider_billing_entries` and never `starlink_accounts`.
 * Ten thousand devices with no supplier payment in the period produce no
 * invoice rows at all; seven hundred payments produce seven hundred. The
 * account table is consulted only to PRESENT a row that a payment already put
 * there.
 *
 * ## The period rule
 *
 * Membership is `paid_on` inside the period, inclusive at both ends. A payment
 * registered later but PAID on the 15th belongs to 1-15 forever — it never
 * leaks into 16-EOM because it was typed in on the 20th.
 *
 * ## Undated rows
 *
 * A current entry with no `paid_on` belongs to no period. It is excluded from
 * every file and COUNTED, so the omission is reportable rather than invisible.
 * It is never guessed into a period and never substituted from `recorded_at`.
 *
 * The count is ledger-wide rather than month-scoped, and that replaced the
 * opposite rule. `billing_month` is `Y-m` of `paid_on` BY CONSTRUCTION, so a
 * row with no `paid_on` carries a month that did not come from a payment date —
 * filing metadata the 2026-09-08 refile deliberately left alone. Counting by it
 * answered a question about September using a value that is not evidence about
 * September.
 *
 * ## The account is RESOLVED
 *
 * A capture made before Data Entry created the account leaves the stored link
 * null forever. The population resolves such a row through its exact ACC the
 * same way الرقم does — otherwise one line prints an account number with no
 * classification beside it, lands in غير_مصنف, and is priced at 130 while the
 * account itself says 65.
 */
final class InvoicePopulationTest extends TestCase
{
    use RefreshDatabase;

    private function population(): InvoicePopulation
    {
        return app(InvoicePopulation::class);
    }

    private function periodA(): InvoicePeriod
    {
        return InvoicePeriod::a('2026-09', 15);
    }

    // ---- the source is provider billing, never the account table -------------

    public function test_accounts_with_no_provider_billing_entry_produce_no_rows(): void
    {
        // Ten devices, zero payments. The invoice is empty, not ten rows.
        for ($i = 0; $i < 10; $i++) {
            $this->account('ACC-IDLE-'.$i, ['account_number' => (string) (900 + $i)]);
        }

        $result = $this->population()->forPeriod($this->periodA());

        $this->assertCount(0, $result->rows);
        $this->assertSame(0, $this->population()->globalUndatedCount());
    }

    public function test_only_entries_inside_the_period_are_included(): void
    {
        $inside = $this->entry(['paid_on' => '2026-09-08']);
        $edgeFirst = $this->entry(['paid_on' => '2026-09-01']);
        $edgeLast = $this->entry(['paid_on' => '2026-09-15']);
        $this->entry(['paid_on' => '2026-09-16']);   // period B
        $this->entry(['paid_on' => '2026-08-31']);   // previous month

        $ids = array_map(fn ($r) => $r->entry->id, $this->population()->forPeriod($this->periodA())->rows);
        sort($ids);

        $expected = [$inside->id, $edgeFirst->id, $edgeLast->id];
        sort($expected);
        $this->assertSame($expected, $ids);
    }

    /**
     * The late-entry rule, stated as the business states it.
     *
     * Registered on the 20th, PAID on the 15th. It is period A's row and it
     * must never appear in period B merely because it arrived late.
     */
    public function test_a_late_registration_belongs_to_the_day_it_was_paid(): void
    {
        $late = $this->entry(['paid_on' => '2026-09-15', 'recorded_at' => '2026-09-20 21:15:00']);

        $inA = array_map(fn ($r) => $r->entry->id, $this->population()->forPeriod($this->periodA())->rows);
        $inB = array_map(fn ($r) => $r->entry->id, $this->population()->forPeriod(InvoicePeriod::b('2026-09', 15))->rows);

        $this->assertContains($late->id, $inA);
        $this->assertNotContains($late->id, $inB, 'a late registration leaked into period B');
    }

    public function test_superseded_and_deleted_entries_are_excluded(): void
    {
        $live = $this->entry(['paid_on' => '2026-09-08']);
        $this->entry(['paid_on' => '2026-09-08', 'superseded_at' => now()]);
        $this->entry(['paid_on' => '2026-09-08', 'deleted_at' => now()]);

        $rows = $this->population()->forPeriod($this->periodA())->rows;

        $this->assertCount(1, $rows);
        $this->assertSame($live->id, $rows[0]->entry->id);
    }

    // ---- undated -------------------------------------------------------------

    public function test_an_entry_with_no_paid_on_is_excluded_and_counted(): void
    {
        $this->entry(['paid_on' => '2026-09-08']);
        $this->entry(['paid_on' => null, 'billing_month' => '2026-09']);
        $this->entry(['paid_on' => null, 'billing_month' => '2026-09']);

        $result = $this->population()->forPeriod($this->periodA());

        $this->assertCount(1, $result->rows, 'an undated entry was guessed into the period');
        $this->assertSame(2, $this->population()->globalUndatedCount(), 'the omission was not reported');
    }

    /**
     * Replaces `test_undated_entries_of_another_month_are_not_counted_here`,
     * which asserted the opposite rule and was wrong about its own evidence.
     *
     * It scoped the count by `billing_month`, reasoning that a figure shown
     * beside a period should belong to that period's month. But `billing_month`
     * is `Y-m` of `paid_on` by construction — so on a row where `paid_on` is
     * NULL it was never derived from a payment at all, and holds whatever legacy
     * filing left behind. Month-scoping therefore decided which rows to warn
     * about using a value that is not evidence, and silently hid every undated
     * row whose legacy month happened to differ.
     */
    public function test_the_undated_count_is_ledger_wide_and_not_scoped_by_a_legacy_month(): void
    {
        $this->entry(['paid_on' => null, 'billing_month' => '2026-09']);
        $this->entry(['paid_on' => null, 'billing_month' => '2026-08']);
        $this->entry(['paid_on' => null, 'billing_month' => '2024-01']);
        // A dated row is not undated, whatever month it is filed under.
        $this->entry(['paid_on' => '2026-09-08']);

        $this->assertSame(3, $this->population()->globalUndatedCount());
    }

    public function test_a_removed_entry_is_not_counted_as_undated(): void
    {
        // Control: the count is over CURRENT rows, so logical deletion and
        // supersession drop out of it exactly as they drop out of the period.
        $this->entry(['paid_on' => null, 'deleted_at' => now()]);
        $this->entry(['paid_on' => null, 'superseded_at' => now()]);

        $this->assertSame(0, $this->population()->globalUndatedCount());
    }

    // ---- the account is resolved, not read off the stored link ---------------

    /**
     * The ordinary order of work: money captured before Data Entry.
     *
     * The capture stores no `starlink_account_id` and never will. Reading
     * `$entry->account` therefore left this row with an account number and
     * nothing else — unclassified, mispriced, in the wrong file.
     */
    public function test_an_account_created_after_the_capture_is_resolved_by_its_acc(): void
    {
        $classification = Classification::query()->create(['name' => 'تصنيف لاحق']);
        $entity = $this->entity('جهة لاحقة', $classification->id);

        $entry = $this->entry([
            'paid_on' => '2026-09-08',
            'amount_usd' => '40.00',
            'acc_snapshot' => 'ACC-LATE',
            'starlink_account_id' => null,
        ]);

        // Data Entry creates the account days later, with the same ACC.
        $this->account('ACC-LATE', [
            'account_number' => '777',
            'classification_id' => $classification->id,
            'entity_id' => $entity->id,
            'ameen_code' => 'AM-LATE',
            'financial_value_amount' => '65.00',
        ]);

        $result = $this->population()->forPeriod($this->periodA());
        $row = $result->rows[0];

        $this->assertSame($entry->id, $row->entry->id);
        $this->assertSame($classification->id, $row->classificationId, 'a known account was filed as unclassified');
        $this->assertSame('جهة لاحقة', $row->entityName);
        $this->assertSame('AM-LATE', $row->ameenCode);
        $this->assertSame('777', $row->accountNumber);
        $this->assertSame(0, $result->unclassifiedCount);
        // The half nobody would notice: 40 is under 55 and the account is priced
        // at 65 USD, so this bills 65. Unresolved, it billed 130.
        $this->assertSame('65.00', $row->customerDue->toDecimalString());
    }

    public function test_the_stored_link_wins_over_a_current_acc_match(): void
    {
        // A Starlink transfer issues a new ACC for the same dish, so the ACC on
        // an old payment can now belong to a different account entirely. The
        // payment is still about the account it was captured against.
        $linkedClass = Classification::query()->create(['name' => 'المرتبط']);
        $otherClass = Classification::query()->create(['name' => 'الآخر']);

        $linked = $this->account('ACC-OLD', ['account_number' => '111', 'classification_id' => $linkedClass->id]);
        $this->account('ACC-MOVED', ['account_number' => '222', 'classification_id' => $otherClass->id]);

        $this->entry([
            'paid_on' => '2026-09-08',
            'acc_snapshot' => 'ACC-MOVED',
            'starlink_account_id' => $linked->id,
        ]);

        $row = $this->population()->forPeriod($this->periodA())->rows[0];

        $this->assertSame($linkedClass->id, $row->classificationId);
        $this->assertSame('111', $row->accountNumber);
    }

    public function test_the_database_refuses_two_accounts_sharing_one_acc(): void
    {
        /*
         * The "two matches count as none" branch, and where it is actually
         * prevented.
         *
         * `acc_number` is UNIQUE as of the 2026-08-24 secondary-identifier
         * migration, so the resolver's ambiguity branch is unreachable through
         * this schema and cannot be exercised by building the state — the
         * attempt below is refused by the database, which is the real guard.
         *
         * The branch stays in the resolver rather than being simplified away: a
         * unique index is a deployment fact, absent mid-migration and on a
         * restored estate, and the day it is relaxed the resolver must decline
         * rather than attach one account's classification and price to another
         * account's payment. A test asserting only the resolvable case would
         * not have said so.
         */
        $classification = Classification::query()->create(['name' => 'تصنيف']);
        $this->account('ACC-DUP', ['account_number' => '301', 'classification_id' => $classification->id]);

        $this->expectException(QueryException::class);

        $this->account('ACC-DUP', ['account_number' => '302', 'classification_id' => $classification->id]);
    }

    // ---- current master data -------------------------------------------------

    public function test_a_row_carries_the_accounts_current_classification_and_entity(): void
    {
        $classification = Classification::query()->create(['name' => 'تصنيف ابو محمد']);
        $entity = $this->entity('جهة الشمال', $classification->id);
        $account = $this->account('ACC-LINKED', [
            'account_number' => '453',
            'classification_id' => $classification->id,
            'entity_id' => $entity->id,
            'ameen_code' => 'AM-77',
            'financial_value_amount' => '65.00',
        ]);

        $this->entry(['paid_on' => '2026-09-08', 'acc_snapshot' => 'ACC-LINKED', 'starlink_account_id' => $account->id]);

        $row = $this->population()->forPeriod($this->periodA())->rows[0];

        $this->assertSame($classification->id, $row->classificationId);
        $this->assertSame('تصنيف ابو محمد', $row->classificationName);
        $this->assertSame('جهة الشمال', $row->entityName);
        $this->assertSame('AM-77', $row->ameenCode);
        $this->assertSame('453', $row->accountNumber);
    }

    public function test_a_move_between_classifications_is_reflected_immediately(): void
    {
        $old = Classification::query()->create(['name' => 'القديم']);
        $new = Classification::query()->create(['name' => 'الجديد']);
        $account = $this->account('ACC-MOVE', ['classification_id' => $old->id]);
        $this->entry(['paid_on' => '2026-09-08', 'acc_snapshot' => 'ACC-MOVE', 'starlink_account_id' => $account->id]);

        $account->forceFill(['classification_id' => $new->id])->save();

        // CURRENT master data wins; there is no historical hierarchy snapshot.
        $this->assertSame($new->id, $this->population()->forPeriod($this->periodA())->rows[0]->classificationId);
    }

    // ---- unclassified is never dropped ---------------------------------------

    public function test_an_entry_with_no_account_is_kept_as_unclassified(): void
    {
        $orphan = $this->entry(['paid_on' => '2026-09-08', 'acc_snapshot' => 'ACC-NOBODY', 'starlink_account_id' => null]);

        $result = $this->population()->forPeriod($this->periodA());

        $this->assertCount(1, $result->rows, 'an unmatched financial row was dropped');
        $this->assertSame($orphan->id, $result->rows[0]->entry->id);
        $this->assertNull($result->rows[0]->classificationId);
        $this->assertSame(1, $result->unclassifiedCount);
    }

    public function test_an_account_without_a_classification_is_kept_as_unclassified(): void
    {
        $account = $this->account('ACC-NOCLASS', ['classification_id' => null]);
        $this->entry(['paid_on' => '2026-09-08', 'acc_snapshot' => 'ACC-NOCLASS', 'starlink_account_id' => $account->id]);

        $result = $this->population()->forPeriod($this->periodA());

        $this->assertCount(1, $result->rows);
        $this->assertNull($result->rows[0]->classificationId);
        $this->assertSame(1, $result->unclassifiedCount);
    }

    // ---- pricing is applied per row ------------------------------------------

    public function test_each_row_carries_its_computed_customer_due(): void
    {
        $account = $this->account('ACC-P', [
            'financial_value_amount' => '65.00',
        ]);

        $this->entry(['paid_on' => '2026-09-08', 'amount_usd' => '55.00', 'acc_snapshot' => 'ACC-X1']);
        $this->entry(['paid_on' => '2026-09-09', 'amount_usd' => '40.00', 'acc_snapshot' => 'ACC-P', 'starlink_account_id' => $account->id]);
        $this->entry(['paid_on' => '2026-09-10', 'amount_usd' => '115.00', 'acc_snapshot' => 'ACC-X2']);

        $dues = array_map(
            fn ($r) => $r->customerDue->toDecimalString(),
            $this->population()->forPeriod($this->periodA())->rows,
        );
        // SORT_STRING explicitly: PHP's default compares numeric strings
        // numerically, which would order these 65, 65, 130 and make the
        // expectation depend on PHP's comparison rules rather than on pricing.
        sort($dues, SORT_STRING);

        $this->assertSame(['130.00', '65.00', '65.00'], $dues);
    }

    public function test_a_commercial_customer_price_is_frozen_without_changing_supplier_cost(): void
    {
        $plan = CommercialPlan::create([
            'key' => 'invoice-snapshot', 'name_ar' => 'باقة تجريبية', 'status' => 'active',
            'visible_in_new_activation' => true,
        ]);
        $price = CommercialPlanPrice::create([
            'commercial_plan_id' => $plan->id, 'currency' => 'USD', 'minor_unit_exponent' => 2,
            'sell_price_minor' => 11500, 'cost_minor' => 8200, 'billing_cycle' => 'monthly',
            'effective_from' => now()->subDay(),
        ]);
        $account = $this->account('ACC-COMMERCIAL', [
            'commercial_plan_id' => $plan->id,
            'commercial_plan_price_id' => $price->id,
        ]);
        $entry = $this->entry([
            'paid_on' => '2026-09-08', 'amount_usd' => '71.25',
            'acc_snapshot' => 'ACC-COMMERCIAL', 'starlink_account_id' => $account->id,
        ]);

        $row = $this->rowFor($this->population()->forPeriod($this->periodA()), $entry->id);

        $this->assertNotNull($row);
        $this->assertSame('115.00', $row->customerDue->toDecimalString());
        $this->assertSame('71.25', (string) $entry->fresh()->amount_usd, 'supplier ledger cost was rewritten');
        $this->assertSame(8200, $price->fresh()->cost_minor, 'commercial internal cost was rewritten');
        $this->assertNotSame(
            InvoiceFingerprint::billing('71.25', '2026-09', '2026-09-08', null),
            $row->billingFingerprint,
            'the customer price snapshot must participate in invoice revision detection',
        );
    }

    // ---- the resolution is batched -------------------------------------------

    /**
     * Query count does not grow with the number of rows.
     *
     * An invoice period can hold seven hundred payments, and both the account
     * number and the master data are resolved per row. Done naively that is two
     * queries per line of the workbook. The claim "it is batch-resolved" is
     * cheap to make and was made before anything measured it, so this measures
     * it: the same work over three times as many entries must cost the same
     * number of queries, not three times as many.
     */
    public function test_resolution_does_not_add_a_query_per_row(): void
    {
        $classification = Classification::query()->create(['name' => 'تصنيف']);

        $countFor = function (int $entries) use ($classification): int {
            ProviderBillingEntry::query()->forceDelete();
            StarlinkAccount::query()->forceDelete();

            for ($i = 0; $i < $entries; $i++) {
                $acc = 'ACC-N'.$i;
                $account = $this->account($acc, [
                    'account_number' => (string) (600 + $i),
                    'classification_id' => $classification->id,
                ]);
                // Half linked, half resolved by ACC, so both branches of the
                // resolver are exercised at every size.
                $this->entry([
                    'paid_on' => '2026-09-08',
                    'acc_snapshot' => $acc,
                    'starlink_account_id' => $i % 2 === 0 ? $account->id : null,
                ]);
            }

            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->population()->forPeriod($this->periodA());
            $count = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $count;
        };

        $small = $countFor(2);
        $large = $countFor(6);

        $this->assertSame($small, $large, "query count grew with row count: {$small} -> {$large}");
    }

    // ---- fingerprints --------------------------------------------------------

    public function test_every_row_carries_both_fingerprints(): void
    {
        $this->entry(['paid_on' => '2026-09-08']);

        $row = $this->population()->forPeriod($this->periodA())->rows[0];

        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $row->billingFingerprint);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $row->masterDataFingerprint);
        $this->assertNotSame($row->billingFingerprint, $row->masterDataFingerprint);
    }

    // ---- helpers -------------------------------------------------------------

    /**
     * An entity under a classification.
     *
     * `classification_id` is force-filled: Entity's $fillable is name/short_name/code
     * only, so passing it to create() silently drops it and the row then fails
     * the NOT NULL constraint.
     */
    private function entity(string $name, int $classificationId): Entity
    {
        $entity = new Entity;
        $entity->forceFill(['name' => $name, 'classification_id' => $classificationId])->save();

        return $entity;
    }

    // ---- financial status: مجاني is invoiced at zero -------------------------

    /**
     * Replaces `test_a_free_account_is_excluded_from_the_population`.
     *
     * That test asserted the opposite — a free device produced NO row — and it
     * was right until Finance changed the contract. The device is invoiced now,
     * at 0.00, because "we are not billing for this one" is something the
     * archive has to be able to say: a row that is simply absent is
     * indistinguishable from a device nobody captured a payment for, and Finance
     * could not tell the two apart without opening the ledger.
     *
     * What did NOT change is the ledger. The supplier was still paid and that
     * payment is still recorded untouched; this rule has only ever decided what
     * a generated document says.
     */
    public function test_a_free_account_is_invoiced_at_zero_rather_than_dropped(): void
    {
        $classification = Classification::query()->create(['name' => 'تصنيف']);
        $free = $this->account('ACC-FREE', [
            'account_number' => '401',
            'classification_id' => $classification->id,
            'financial_status' => 'مجاني',
        ]);
        $this->account('ACC-PAID', [
            'account_number' => '402',
            'classification_id' => $classification->id,
            'financial_status' => 'مدفوع',
        ]);

        $freeEntry = $this->entry(['starlink_account_id' => $free->id, 'acc_snapshot' => 'ACC-FREE']);
        $this->entry(['acc_snapshot' => 'ACC-PAID']);

        $result = $this->population()->forPeriod($this->periodA());

        $this->assertCount(2, $result->rows, 'the free device lost its invoice row');

        $row = $this->rowFor($result, $freeEntry->id);
        $this->assertNotNull($row, 'the free device produced no row');
        $this->assertTrue($row->isFree);
        $this->assertSame('0.00', $row->customerDue->toDecimalString());

        // The classification is still on the row — the free workbook is where
        // Finance reads which branch each unbilled device belongs to.
        $this->assertSame((int) $classification->id, (int) $row->classificationId);
        $this->assertSame('تصنيف', $row->classificationName);

        // The money is still on the books, exactly as before.
        $this->assertNotNull(ProviderBillingEntry::query()->find($freeEntry->id));
    }

    public function test_a_billed_row_beside_it_is_priced_normally(): void
    {
        // The control. A population that zeroed everything would satisfy the
        // assertions above completely.
        $classification = Classification::query()->create(['name' => 'تصنيف']);
        $paid = $this->account('ACC-BILLED', [
            'account_number' => '410',
            'classification_id' => $classification->id,
            'financial_status' => 'مدفوع',
        ]);
        $entry = $this->entry([
            'starlink_account_id' => $paid->id,
            'acc_snapshot' => 'ACC-BILLED',
            'amount_usd' => '200.00',
        ]);

        $row = $this->rowFor($this->population()->forPeriod($this->periodA()), $entry->id);

        $this->assertNotNull($row);
        $this->assertFalse($row->isFree);
        $this->assertSame('250.00', $row->customerDue->toDecimalString());
    }

    /**
     * Replaces `test_an_excluded_free_row_is_not_counted_as_unclassified`.
     *
     * The trap is unchanged and the reason is unchanged; only the mechanism
     * moved. غير_مصنف exists for rows whose classification could not be
     * determined, and a free device's classification is perfectly well known —
     * it simply is not billed. Counting it there would put a device nobody owes
     * money for into the file Finance investigates.
     *
     * It used to be true because the row was not in the population at all. Now
     * the row IS there and the count is derived from the workbook each row
     * actually goes to, so a free row — classified or not — is never counted.
     */
    public function test_a_free_row_is_never_counted_as_unclassified(): void
    {
        $classification = Classification::query()->create(['name' => 'تصنيف']);
        $free = $this->account('ACC-FREE2', [
            'account_number' => '403',
            'classification_id' => $classification->id,
            'financial_status' => 'مجاني',
        ]);
        $this->entry(['starlink_account_id' => $free->id, 'acc_snapshot' => 'ACC-FREE2']);

        $result = $this->population()->forPeriod($this->periodA());

        $this->assertCount(1, $result->rows);
        $this->assertSame(0, $result->unclassifiedCount, 'a free device was reported as unclassified');
    }

    public function test_a_free_row_with_no_classification_is_still_not_unclassified(): void
    {
        /*
         * The sharper half of the same rule, and the one a naive implementation
         * gets wrong: this row's classification really IS null, so a count
         * tallied from `classification_id` alone would include it — while the
         * archive writes it to مجاني.xlsx, where it is not an unclassified row
         * at all. The count means "rows in غير_مصنف.xlsx" and has to keep
         * meaning that.
         */
        $free = $this->account('ACC-FREE3', [
            'account_number' => '404',
            'financial_status' => 'مجاني',
        ]);
        $this->entry(['starlink_account_id' => $free->id, 'acc_snapshot' => 'ACC-FREE3']);

        $result = $this->population()->forPeriod($this->periodA());

        $this->assertCount(1, $result->rows);
        $this->assertNull($result->rows[0]->classificationId);
        $this->assertTrue($result->rows[0]->isFree);
        $this->assertSame(0, $result->unclassifiedCount);
    }

    public function test_an_ordinary_row_with_no_classification_still_counts(): void
    {
        // The control for the two above: the count must still count something.
        $this->entry(['starlink_account_id' => null, 'acc_snapshot' => 'ACC-NOONE']);

        $this->assertSame(1, $this->population()->forPeriod($this->periodA())->unclassifiedCount);
    }

    public function test_surrounding_whitespace_does_not_defeat_the_free_rule(): void
    {
        // A value pasted from a spreadsheet carries NBSP and bidi marks and is
        // still the same word. Unchanged normalisation — only the consequence
        // moved from exclusion to a zero price.
        foreach ([' مجاني ', "\u{00A0}مجاني", "مجاني\u{200F}"] as $index => $spelling) {
            $account = $this->account('ACC-WS'.$index, [
                'account_number' => '5'.$index.'0',
                'financial_status' => $spelling,
            ]);
            $this->entry(['starlink_account_id' => $account->id, 'acc_snapshot' => 'ACC-WS'.$index]);
        }

        $rows = $this->population()->forPeriod($this->periodA())->rows;

        $this->assertCount(3, $rows);
        foreach ($rows as $row) {
            $this->assertTrue($row->isFree, 'a whitespace-padded مجاني was billed');
            $this->assertSame('0.00', $row->customerDue->toDecimalString());
        }
    }

    public function test_a_similar_but_different_status_is_still_billed(): void
    {
        /*
         * The control, and the reason no fuzzy matching was added. Only the
         * owner's exact word is free. `مجانا` is a different string and this
         * column is free text with no canonical vocabulary in the repository —
         * guessing which words mean free would decide, silently, that a device
         * is billed at nothing.
         */
        foreach (['مجانا', 'غير مجاني', 'free', 'مجاني جزئي'] as $index => $status) {
            $account = $this->account('ACC-NEAR'.$index, [
                'account_number' => '6'.$index.'0',
                'financial_status' => $status,
            ]);
            $this->entry(['starlink_account_id' => $account->id, 'acc_snapshot' => 'ACC-NEAR'.$index]);
        }

        $rows = $this->population()->forPeriod($this->periodA())->rows;

        $this->assertCount(4, $rows);
        foreach ($rows as $row) {
            $this->assertFalse($row->isFree, "'{$row->entry->acc_snapshot}' was treated as free");
            $this->assertNotSame('0.00', $row->customerDue->toDecimalString());
        }
    }

    public function test_a_null_financial_status_is_not_free(): void
    {
        // Nobody has said anything about this device, which is not the same as
        // somebody saying it is free.
        $account = $this->account('ACC-NULLSTATUS', [
            'account_number' => '670',
            'financial_status' => null,
        ]);
        $entry = $this->entry(['starlink_account_id' => $account->id, 'acc_snapshot' => 'ACC-NULLSTATUS']);

        $row = $this->rowFor($this->population()->forPeriod($this->periodA()), $entry->id);

        $this->assertNotNull($row);
        $this->assertFalse($row->isFree);
    }

    public function test_an_unresolved_entry_is_never_assumed_free(): void
    {
        /*
         * Unchanged, and it matters more now than it did. Free no longer means
         * "dropped", it means "billed at 0.00" — so a wrong guess here would
         * zero out real money inside the invoice rather than merely omit a row,
         * and the total at the bottom would be quietly short.
         */
        $this->entry(['starlink_account_id' => null, 'acc_snapshot' => 'ACC-NOBODY']);

        $result = $this->population()->forPeriod($this->periodA());

        $this->assertCount(1, $result->rows);
        $this->assertFalse($result->rows[0]->isFree);
        $this->assertNotSame('0.00', $result->rows[0]->customerDue->toDecimalString());
        $this->assertSame(1, $result->unclassifiedCount);
    }

    /** The row for one entry, or null. */
    private function rowFor(InvoicePopulationResult $result, int|string $entryId): ?InvoiceRow
    {
        foreach ($result->rows as $row) {
            if ((int) $row->entry->id === (int) $entryId) {
                return $row;
            }
        }

        return null;
    }

    /**
     * An account. Created explicitly because StarlinkAccount has no factory in
     * this codebase, and the financial and Ameen columns are force-filled
     * because they are SENSITIVE_FIELDS and deliberately not mass-assignable.
     *
     * @param  array<string,mixed>  $attributes
     */
    private function account(string $accNumber, array $attributes = []): StarlinkAccount
    {
        $account = StarlinkAccount::createWithNumber([
            'account_number' => $attributes['account_number'] ?? ('N'.substr(md5($accNumber), 0, 6)),
            'acc_number' => $accNumber,
            'device_type' => 'standard',
        ]);

        unset($attributes['account_number']);
        if ($attributes !== []) {
            $account->forceFill($attributes)->save();
        }

        return $account->refresh();
    }

    /** @param array<string,mixed> $overrides */
    private function entry(array $overrides = []): ProviderBillingEntry
    {
        $entry = new ProviderBillingEntry;
        foreach (array_merge([
            'public_id' => (string) Str::ulid(),
            'submission_uuid' => (string) Str::uuid(),
            'starlink_account_id' => null,
            'acc_snapshot' => 'ACC-'.Str::random(6),
            'billing_account' => 'bg.6',
            'amount_usd' => '115.00',
            'billing_month' => '2026-09',
            'billing_period_month' => '2026-09',
            'due_date' => '2026-09-06',
            'paid_on' => '2026-09-08',
            'match_state' => ProviderBillingEntry::MATCHED,
            'recorded_by_user_id' => User::factory()->create()->id,
            'recorded_at' => now(),
        ], $overrides) as $key => $value) {
            $entry->{$key} = $value;
        }
        $entry->save();

        return $entry;
    }
}
