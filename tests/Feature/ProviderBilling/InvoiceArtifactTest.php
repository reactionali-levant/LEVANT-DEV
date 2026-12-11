<?php

declare(strict_types=1);

namespace Tests\Feature\ProviderBilling;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\ProviderBillingEntry;
use App\Modules\Accounts\Models\ProviderBillingInvoiceBatch;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\ProviderBilling\Invoicing\InvoiceArtifactBuilder;
use App\Modules\Accounts\Services\ProviderBilling\Invoicing\InvoiceGenerator;
use App\Modules\Accounts\ValueObjects\InvoicePeriod;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PHPUnit\Framework\AssertionFailedError;
use Tests\TestCase;
use ZipArchive;

/**
 * The ZIP a revision IS — opened and read, not merely asserted to exist.
 *
 * A file being present proves almost nothing about a financial document. These
 * tests extract the archive and look inside, because the failure that matters
 * is a revision whose stored numbers describe one thing and whose workbook
 * contains another.
 *
 * ## The invariant under test
 *
 * The artifact is built from the SAME population that produced the batch, inside
 * the same transaction. So a committed revision always has a readable archive,
 * and a failed archive leaves no revision behind at all.
 */
final class InvoiceArtifactTest extends TestCase
{
    use RefreshDatabase;

    private function period(): InvoicePeriod
    {
        return InvoicePeriod::a('2026-09', 15);
    }

    private function generate(): ProviderBillingInvoiceBatch
    {
        return app(InvoiceGenerator::class)
            ->generate($this->period(), User::factory()->create(['role' => User::ROLE_ADMIN]))
            ->batch;
    }

    // ---- the archive exists, and it is readable ------------------------------

    public function test_a_generated_revision_has_a_readable_archive(): void
    {
        $this->entry(['paid_on' => '2026-09-08']);

        $batch = $this->generate();

        $this->assertNotNull($batch->zip_disk_path);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', (string) $batch->zip_sha256);
        $this->assertTrue(
            Storage::disk(InvoiceArtifactBuilder::DISK)->exists($batch->zip_disk_path),
            'the revision committed without its archive on disk',
        );

        // Opened with a consistency check, not merely stat-ed: a present file
        // that no ZIP reader accepts is the failure this is looking for.
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($this->absolutePath($batch), ZipArchive::CHECKCONS) === true);
        $zip->close();
    }

    public function test_the_stored_digest_matches_the_bytes_on_disk(): void
    {
        // The digest is what lets anybody verify later that the file is still
        // the one the revision was cut from. If it is computed over anything
        // other than the archive itself, it is decoration.
        $this->entry(['paid_on' => '2026-09-08']);

        $batch = $this->generate();

        $this->assertSame(
            hash_file('sha256', $this->absolutePath($batch)),
            $batch->zip_sha256,
        );
    }

    // ---- one workbook per classification -------------------------------------

    public function test_each_classification_gets_its_own_workbook_and_entity_is_not_a_file(): void
    {
        $north = Classification::query()->create(['name' => 'الشمال']);
        $south = Classification::query()->create(['name' => 'الجنوب']);
        // Two DIFFERENT entities inside one classification: they must share a
        // workbook, because a branch's invoice is the classification's invoice.
        $first = $this->entity('جهة أولى', $north->id);
        $second = $this->entity('جهة ثانية', $north->id);

        $this->entryFor($this->account('ACC-N1', $north->id, $first->id), '2026-09-08');
        $this->entryFor($this->account('ACC-N2', $north->id, $second->id), '2026-09-09');
        $this->entryFor($this->account('ACC-S1', $south->id, null), '2026-09-10');

        $batch = $this->generate();
        $names = $this->entryNames($batch);

        $this->assertEqualsCanonicalizing(['الشمال.xlsx', 'الجنوب.xlsx'], $names);
        $this->assertSame(2, $batch->classification_file_count);
    }

    public function test_an_unresolved_row_goes_to_the_unclassified_workbook(): void
    {
        $north = Classification::query()->create(['name' => 'الشمال']);
        $this->entryFor($this->account('ACC-N1', $north->id, null), '2026-09-08');
        // No account at all: money with an owner nobody can name.
        $this->entry(['paid_on' => '2026-09-09', 'acc_snapshot' => 'ACC-NOBODY']);

        $batch = $this->generate();

        $this->assertEqualsCanonicalizing(
            ['الشمال.xlsx', 'غير_مصنف.xlsx'],
            $this->entryNames($batch),
            'an unmatched financial row was dropped from the archive',
        );
        $this->assertSame(1, $batch->unclassified_count);
    }

    public function test_every_row_appears_exactly_once_across_the_archive(): void
    {
        /*
         * The financial invariant, counted across ALL workbooks rather than
         * within one. A row in two files bills a classification twice; a row in
         * none loses the money silently, and both leave the file COUNT looking
         * correct.
         */
        $north = Classification::query()->create(['name' => 'الشمال']);
        $south = Classification::query()->create(['name' => 'الجنوب']);

        $accs = ['ACC-A', 'ACC-B', 'ACC-C'];
        $this->entryFor($this->account('ACC-A', $north->id, null), '2026-09-08');
        $this->entryFor($this->account('ACC-B', $north->id, null), '2026-09-09');
        $this->entryFor($this->account('ACC-C', $south->id, null), '2026-09-10');

        $batch = $this->generate();
        $body = $this->allRowText($batch);

        foreach ($accs as $acc) {
            $this->assertSame(1, substr_count($body, $acc), "{$acc} did not appear exactly once");
        }
        $this->assertSame(3, $batch->entry_count);
    }

    // ---- مجاني.xlsx ----------------------------------------------------------

    /**
     * The archive Finance asked for, built once and asserted from every angle
     * the contract names.
     *
     * Two paid rows from one classification, one from another, a free row from
     * EACH of those two classifications, and one unresolved paid row. The free
     * rows come from different branches on purpose: the whole question this file
     * answers is whether they end up together.
     *
     * @return array{0:ProviderBillingInvoiceBatch,1:array<string,string>}
     */
    private function mandatedPeriod(): array
    {
        $north = Classification::query()->create(['name' => 'الشمال']);
        $south = Classification::query()->create(['name' => 'الجنوب']);
        $northEntity = $this->entity('جهة الشمال', $north->id);
        $southEntity = $this->entity('جهة الجنوب', $south->id);

        $this->entryFor($this->account('ACC-N1', $north->id, $northEntity->id), '2026-09-08');
        $this->entryFor($this->account('ACC-N2', $north->id, $northEntity->id), '2026-09-09');
        $this->entryFor($this->account('ACC-S1', $south->id, $southEntity->id), '2026-09-10');

        $this->entryFor($this->account('ACC-NFREE', $north->id, $northEntity->id, 'مجاني'), '2026-09-11');
        $this->entryFor($this->account('ACC-SFREE', $south->id, $southEntity->id, 'مجاني'), '2026-09-12');

        $this->entry(['paid_on' => '2026-09-13', 'acc_snapshot' => 'ACC-NOBODY']);

        return [$this->generate(), [
            'paid' => 'ACC-N1', 'paidTwo' => 'ACC-N2', 'paidSouth' => 'ACC-S1',
            'freeNorth' => 'ACC-NFREE', 'freeSouth' => 'ACC-SFREE', 'unresolved' => 'ACC-NOBODY',
        ]];
    }

    public function test_the_archive_holds_exactly_the_four_expected_buckets(): void
    {
        [$batch] = $this->mandatedPeriod();

        $this->assertEqualsCanonicalizing(
            ['الشمال.xlsx', 'الجنوب.xlsx', 'مجاني.xlsx', 'غير_مصنف.xlsx'],
            $this->entryNames($batch),
        );
    }

    public function test_every_entry_still_appears_exactly_once_across_the_whole_zip(): void
    {
        /*
         * The financial invariant, now across three kinds of bucket. A free row
         * written to both مجاني.xlsx and its classification workbook would bill
         * the branch for a device it owes nothing on AND list it as free; one
         * written to neither loses the device entirely. Both leave the file
         * count looking correct, which is why this counts occurrences in the
         * bytes rather than trusting the grouping.
         */
        [$batch, $accs] = $this->mandatedPeriod();
        $body = $this->allRowText($batch);

        foreach ($accs as $acc) {
            $this->assertSame(1, substr_count($body, $acc), "{$acc} did not appear exactly once");
        }
    }

    public function test_the_free_workbook_holds_every_free_row_and_nothing_else(): void
    {
        [$batch, $accs] = $this->mandatedPeriod();

        $accColumn = array_column($this->rowsOf($batch, 'مجاني.xlsx'), 1);

        $this->assertEqualsCanonicalizing([$accs['freeNorth'], $accs['freeSouth']], $accColumn);
    }

    public function test_a_free_row_is_absent_from_its_own_classification_workbook(): void
    {
        [$batch, $accs] = $this->mandatedPeriod();

        $north = array_column($this->rowsOf($batch, 'الشمال.xlsx'), 1);
        $south = array_column($this->rowsOf($batch, 'الجنوب.xlsx'), 1);

        $this->assertEqualsCanonicalizing([$accs['paid'], $accs['paidTwo']], $north);
        $this->assertEqualsCanonicalizing([$accs['paidSouth']], $south);
    }

    public function test_a_free_row_is_absent_from_the_unclassified_workbook(): void
    {
        // غير_مصنف is for money whose owner nobody can name. A free device's
        // owner is known — it is simply not billed — and putting it in the file
        // Finance investigates would manufacture an investigation.
        [$batch, $accs] = $this->mandatedPeriod();

        $this->assertSame(
            [$accs['unresolved']],
            array_column($this->rowsOf($batch, 'غير_مصنف.xlsx'), 1),
        );
        $this->assertSame(1, $batch->unclassified_count);
    }

    public function test_the_free_workbook_keeps_the_classification_and_the_entity(): void
    {
        /*
         * The reason one shared file is usable at all. The branch moves off the
         * FILENAME and onto the row, so «which classification is this free
         * device in» is still answerable — without it, مجاني.xlsx would be a
         * list of device numbers and nothing else.
         */
        [$batch] = $this->mandatedPeriod();

        $byAcc = [];
        foreach ($this->rowsOf($batch, 'مجاني.xlsx') as $row) {
            $byAcc[$row[1]] = ['classification' => $row[5], 'entity' => $row[6]];
        }

        $this->assertSame(['classification' => 'الشمال', 'entity' => 'جهة الشمال'], $byAcc['ACC-NFREE']);
        $this->assertSame(['classification' => 'الجنوب', 'entity' => 'جهة الجنوب'], $byAcc['ACC-SFREE']);
    }

    public function test_the_free_workbook_bills_zero_and_the_others_do_not(): void
    {
        [$batch] = $this->mandatedPeriod();

        foreach ($this->rowsOf($batch, 'مجاني.xlsx') as $row) {
            $this->assertSame('0.00', $row[2], "{$row[1]} was billed in the free workbook");
        }

        // The control, in the same archive: 115.00 is below 120, so the ordinary
        // rows carry the flat 130.00 and a blanket zero would fail here.
        foreach ($this->rowsOf($batch, 'الشمال.xlsx') as $row) {
            $this->assertSame('130.00', $row[2]);
        }
    }

    public function test_the_free_workbook_is_one_of_the_counted_files(): void
    {
        // `classification_file_count` is the archive's workbook count — it is
        // rendered as «عدد الملفات» — so the free file is one of them.
        [$batch] = $this->mandatedPeriod();

        $this->assertSame(4, $batch->classification_file_count);
        $this->assertCount(4, $this->entryNames($batch));
    }

    public function test_free_rows_are_real_rows_in_the_batch_and_add_nothing_to_the_total(): void
    {
        [$batch] = $this->mandatedPeriod();

        // Six entries: three paid, two free, one unresolved.
        $this->assertSame(6, $batch->entry_count);

        // Four billable rows at the flat 130.00; the two free ones contribute
        // exactly nothing.
        $this->assertSame('520.00', (string) $batch->total_customer_due_usd);
    }

    public function test_a_classification_with_only_free_rows_gets_no_workbook_of_its_own(): void
    {
        /*
         * An empty file whose name promises an invoice is worse than no file.
         * The branch's only device is free, so every one of its rows is in
         * مجاني.xlsx and there is nothing left to put under الشمال.xlsx.
         */
        $north = Classification::query()->create(['name' => 'الشمال']);
        $south = Classification::query()->create(['name' => 'الجنوب']);

        $this->entryFor($this->account('ACC-FREEONLY', $north->id, null, 'مجاني'), '2026-09-08');
        $this->entryFor($this->account('ACC-PAID', $south->id, null), '2026-09-09');

        $batch = $this->generate();

        $this->assertEqualsCanonicalizing(['الجنوب.xlsx', 'مجاني.xlsx'], $this->entryNames($batch));
        $this->assertSame(2, $batch->classification_file_count);
    }

    public function test_a_period_whose_every_row_is_free_still_produces_the_file(): void
    {
        // The degenerate case, and it must not collapse to an empty archive:
        // "everything this period was free" is an answer somebody asked for.
        $north = Classification::query()->create(['name' => 'الشمال']);
        $this->entryFor($this->account('ACC-F1', $north->id, null, 'مجاني'), '2026-09-08');
        $this->entryFor($this->account('ACC-F2', $north->id, null, 'مجاني'), '2026-09-09');

        $batch = $this->generate();

        $this->assertSame(['مجاني.xlsx'], $this->entryNames($batch));
        $this->assertSame(2, $batch->entry_count);
        $this->assertSame('0.00', (string) $batch->total_customer_due_usd);
        $this->assertSame(0, $batch->unclassified_count);
    }

    public function test_a_classification_named_after_the_free_bucket_keeps_its_own_file(): void
    {
        /*
         * The collision, end to end. A branch literally called «مجاني» would
         * otherwise be written to the free workbook's filename and one of the
         * two would silently win — a whole classification's invoice merged into
         * the list of devices nobody is billed for.
         */
        $awkward = Classification::query()->create(['name' => 'مجاني']);
        $this->entryFor($this->account('ACC-AWK', $awkward->id, null), '2026-09-08');
        $this->entryFor($this->account('ACC-REALFREE', $awkward->id, null, 'مجاني'), '2026-09-09');

        $batch = $this->generate();
        $names = $this->entryNames($batch);

        $this->assertCount(2, $names, 'the classification and the free bucket shared a file');
        $this->assertContains('مجاني.xlsx', $names);
        $this->assertContains('مجاني-'.$awkward->id.'.xlsx', $names);

        $this->assertSame(['ACC-REALFREE'], array_column($this->rowsOf($batch, 'مجاني.xlsx'), 1));
        $this->assertSame(['ACC-AWK'], array_column($this->rowsOf($batch, 'مجاني-'.$awkward->id.'.xlsx'), 1));
    }

    // ---- the workbook matches the owner's template ---------------------------

    /**
     * The seven columns, in the template's order, at its widths.
     *
     * Read back out of a generated file rather than asserted against the
     * constant, because the constant agreeing with itself proves nothing about
     * what an operator opens.
     */
    public function test_the_workbook_matches_the_template_contract(): void
    {
        $north = Classification::query()->create(['name' => 'الشمال']);
        $entity = $this->entity('جهة الشمال', $north->id);
        $account = $this->account('ACC-T1', $north->id, $entity->id);
        $account->forceFill(['ameen_code' => 'AM-9'])->save();
        $this->entryFor($account->refresh(), '2026-09-08');

        $sheet = $this->firstSheet($this->generate());

        $this->assertSame(
            ['رقم الجهاز', 'ACC', 'القيمة المستحقة', 'شهر التفعيل او التجديد', 'رمز الأمين', 'التصنيف', 'الجهة'],
            array_map(fn (string $c): string => (string) $sheet->getCell($c.'1')->getValue(), range('A', 'G')),
            'the header row drifted from the template contract',
        );

        // The template's own widths, and the order is load-bearing: somebody
        // reconciles this against a printed invoice by position.
        foreach (['A' => 12.16, 'B' => 24.0, 'C' => 16.66, 'D' => 18.58, 'E' => 11.83, 'F' => 10.41, 'G' => 10.75] as $column => $width) {
            $this->assertEqualsWithDelta($width, $sheet->getColumnDimension($column)->getWidth(), 0.01, "column {$column} width");
        }

        $font = $sheet->getStyle('A1')->getFont();
        $this->assertSame('Arial', $font->getName());
        $this->assertSame(11, (int) $font->getSize());
        // Plain headers: the template does not embolden them and nothing here
        // invents styling it did not supply.
        $this->assertFalse($font->getBold());
        $this->assertTrue($sheet->getRightToLeft());
    }

    /**
     * The table ends at G, and every column it renders answers to a fingerprint.
     *
     * Two gaps meet here, and neither is caught anywhere else.
     *
     * `test_the_workbook_matches_the_template_contract` reads `range('A', 'G')`,
     * so an EIGHTH column added at H leaves its assertion untouched and it
     * passes. The column-width loop above it reads A..G too. Nothing in this
     * file notices the table growing.
     *
     * And a column whose source field is in NEITHER fingerprint renders a
     * different workbook while `InvoiceDiff::isEmpty()` reports nothing changed
     * — which tells the coordinator to hand back the existing artifact and mint
     * no revision. Finance would receive a file that differs from the one they
     * approved, with the system stating that it does not. That is the exact
     * failure the revision model exists to prevent.
     *
     * So the boundary is asserted from the far side, and the mapping is written
     * down rather than remembered. Adding a column fails this test; the list is
     * the instruction for what to do about it:
     *
     *   رقم الجهاز             → masterData(accountNumber)
     *   ACC                    → masterData(accSnapshot)
     *   القيمة المستحقة         → billing(amountUsd) + masterData(financialValueAmount)
     *   شهر التفعيل او التجديد  → billing(billingPeriodMonth)
     *   رمز الأمين             → masterData(ameenCode)
     *   التصنيف                → masterData(classificationId, classificationName)
     *   الجهة                  → masterData(entityId, entityName)
     *
     * A new column is only safe when its source already appears above, or when
     * it is added to a fingerprint in the same commit.
     */
    public function test_the_table_ends_at_g_so_a_new_column_must_face_the_fingerprints(): void
    {
        $north = Classification::query()->create(['name' => 'الشمال']);
        $entity = $this->entity('جهة الشمال', $north->id);
        $account = $this->account('ACC-T8', $north->id, $entity->id);
        $account->forceFill(['ameen_code' => 'AM-8'])->save();
        $this->entryFor($account->refresh(), '2026-09-08');

        $sheet = $this->firstSheet($this->generate());

        $this->assertNull(
            $sheet->getCell('H1')->getValue(),
            'an eighth column was added to the invoice workbook — put its source field '
            .'in a fingerprint, or a change to it will never produce a revision',
        );

        // The control: G really is the last column that HAS a header, so the
        // assertion above is reading the edge of the table rather than an empty
        // sheet that would satisfy it however the table were built.
        $this->assertSame('الجهة', (string) $sheet->getCell('G1')->getValue());
    }

    public function test_the_row_carries_its_values_in_the_contract_positions(): void
    {
        $north = Classification::query()->create(['name' => 'الشمال']);
        $entity = $this->entity('جهة الشمال', $north->id);
        $account = $this->account('ACC-T2', $north->id, $entity->id);
        $account->forceFill(['ameen_code' => 'AM-9', 'account_number' => '777'])->save();
        $this->entryFor($account->refresh(), '2026-09-08');

        $sheet = $this->firstSheet($this->generate());

        /*
         * «رقم الجهاز» is the business number, and ACC is beside it.
         *
         * The template could not settle which field this column holds — it has
         * no data in it. The repository does: the intake bot asks for «رقم
         * الجهاز» with the examples 1300 and M1514, which is the account_number
         * grammar, and offers «Serial أو UT أو KIT أو ACC» as ALTERNATIVES to
         * it. Serial cannot be an alternative to itself.
         *
         * The second assertion is the one that matters: these are two different
         * identifiers, so the file must not state one fact twice.
         */
        $this->assertSame('777', (string) $sheet->getCell('A2')->getValue());
        $this->assertNotSame(
            (string) $sheet->getCell('B2')->getValue(),
            (string) $sheet->getCell('A2')->getValue(),
            'the device column duplicated ACC',
        );

        $this->assertSame('ACC-T2', (string) $sheet->getCell('B2')->getValue());
        $this->assertSame('130.00', (string) $sheet->getCell('C2')->getValue());
        // Rendered, not raw: «سبتمبر 2026» rather than `2026-09`.
        $this->assertSame('سبتمبر 2026', (string) $sheet->getCell('D2')->getValue());
        $this->assertSame('AM-9', (string) $sheet->getCell('E2')->getValue());
        $this->assertSame('الشمال', (string) $sheet->getCell('F2')->getValue());
        $this->assertSame('جهة الشمال', (string) $sheet->getCell('G2')->getValue());
    }

    /**
     * The two identifier columns hold two different values, explicitly.
     *
     * The reviewer asked for this shape by name: an account number that looks
     * nothing like the ACC beside it, so the assertion cannot pass by accident
     * on a row where they happen to coincide.
     */
    public function test_the_device_number_and_the_acc_are_different_columns(): void
    {
        $north = Classification::query()->create(['name' => 'الشمال']);
        $account = $this->account('ACC-XYZ', $north->id, null);
        $account->forceFill(['account_number' => 'M1234'])->save();
        $this->entryFor($account->refresh(), '2026-09-08');

        $sheet = $this->firstSheet($this->generate());

        $this->assertSame('M1234', (string) $sheet->getCell('A2')->getValue());
        $this->assertSame('ACC-XYZ', (string) $sheet->getCell('B2')->getValue());
    }

    public function test_an_unresolved_account_leaves_the_device_number_blank(): void
    {
        /*
         * Blank, never fabricated. A capture whose account nobody can resolve
         * still has real money on it, so the row appears — with the one cell it
         * cannot honestly fill left empty.
         */
        $this->entry(['paid_on' => '2026-09-08', 'acc_snapshot' => 'ACC-NOBODY']);

        $sheet = $this->firstSheet($this->generate());

        $this->assertNull($sheet->getCell('A2')->getValue());
        $this->assertSame('ACC-NOBODY', (string) $sheet->getCell('B2')->getValue());
        // And the classification cell is blank too: the workbook is NAMED
        // غير_مصنف, which is not the same as the row belonging to a branch
        // called that.
        $this->assertNull($sheet->getCell('F2')->getValue(), 'an unclassified row was given a classification name');
    }

    public function test_an_unresolved_cycle_leaves_the_month_blank(): void
    {
        /*
         * `billing_period_month` NULL renders empty and is NEVER substituted
         * from `billing_month`. They are different facts — one is the provider's
         * published cycle, the other is where the money is filed — and a cell
         * that quietly borrows the second would put a month on an invoice that
         * nobody established.
         */
        $north = Classification::query()->create(['name' => 'الشمال']);
        $account = $this->account('ACC-NOCYCLE', $north->id, null);
        $this->entryFor($account, '2026-09-08');
        ProviderBillingEntry::query()->update(['billing_period_month' => null]);

        $sheet = $this->firstSheet($this->generate());

        $this->assertNull($sheet->getCell('D2')->getValue());
        // The row is still there, with its money.
        $this->assertSame('130.00', (string) $sheet->getCell('C2')->getValue());
    }

    public function test_the_workbook_adds_no_styling_the_template_did_not_supply(): void
    {
        /*
         * No fill, no borders. The template has neither, and a workbook that
         * quietly acquires house styling stops being the document the owner
         * approved — this is the assertion that keeps a later "let us make it
         * look nicer" honest.
         */
        $this->entry(['paid_on' => '2026-09-08']);

        $sheet = $this->firstSheet($this->generate());

        foreach (['A1', 'B2'] as $ref) {
            $style = $sheet->getStyle($ref);
            $this->assertSame('none', $style->getFill()->getFillType(), "{$ref} gained a fill");
            $this->assertSame('none', $style->getBorders()->getBottom()->getBorderStyle(), "{$ref} gained a border");
            $this->assertSame('center', $style->getAlignment()->getHorizontal());
            $this->assertSame('center', $style->getAlignment()->getVertical());
        }
    }

    // ---- an empty period still produces a document ---------------------------

    public function test_a_period_with_no_payments_still_gets_a_valid_empty_archive(): void
    {
        /*
         * Legitimate: the supplier paid nothing after the 15th. It still gets a
         * revision, because "no payments" is an answer and the operator asked.
         *
         * This is also the case ZipArchive cannot express — with no entries its
         * close() reports success and writes no file at all, which would surface
         * far away as an unreadable archive.
         */
        $this->entry(['paid_on' => '2026-09-08']);

        $batch = app(InvoiceGenerator::class)
            ->generate(InvoicePeriod::b('2026-09', 15), User::factory()->create(['role' => User::ROLE_ADMIN]))
            ->batch;

        $this->assertSame(0, $batch->entry_count);
        $this->assertSame(0, $batch->classification_file_count);

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($this->absolutePath($batch), ZipArchive::CHECKCONS) === true, 'the empty archive is not a valid ZIP');
        $this->assertSame(0, $zip->numFiles);
        $zip->close();
    }

    // ---- a failed artifact leaves no revision --------------------------------

    public function test_a_revision_is_not_committed_when_the_archive_cannot_be_built(): void
    {
        /*
         * The rollback half of the invariant, and the reason the ZIP is built
         * inside the transaction. A committed Rev 1 whose document never
         * existed is worse than no revision: the system would report an invoice
         * it cannot produce, and the next generation would number itself Rev 2
         * against a predecessor nobody can open.
         */
        $this->entry(['paid_on' => '2026-09-08']);

        /*
         * Broken for a REAL reason rather than by substituting a throwing
         * double. The builder is final, and more usefully: a stub would prove
         * the generator propagates an exception, not that a genuine storage
         * failure rolls the revision back. The disk root is pointed at an
         * ordinary FILE, so writing a path beneath it cannot succeed.
         */
        $blocker = (string) tempnam(sys_get_temp_dir(), 'not-a-directory-');
        config(['filesystems.disks.'.InvoiceArtifactBuilder::DISK.'.root' => $blocker]);

        try {
            $this->generate();
            $this->fail('generation succeeded despite the archive failing');
        } catch (\Throwable $e) {
            $this->assertNotInstanceOf(AssertionFailedError::class, $e);
        } finally {
            @unlink($blocker);
        }

        $this->assertSame(0, ProviderBillingInvoiceBatch::query()->count(), 'a revision survived a failed artifact');
        $this->assertSame(0, \DB::table('provider_billing_invoice_batch_items')->count());
    }

    // ---- helpers -------------------------------------------------------------

    private function absolutePath(ProviderBillingInvoiceBatch $batch): string
    {
        return Storage::disk(InvoiceArtifactBuilder::DISK)->path((string) $batch->zip_disk_path);
    }

    /** @return list<string> */
    private function entryNames(ProviderBillingInvoiceBatch $batch): array
    {
        $zip = new ZipArchive;
        $zip->open($this->absolutePath($batch));

        $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $names[] = (string) $zip->getNameIndex($i);
        }
        $zip->close();

        return $names;
    }

    /** Every workbook's raw XML, concatenated — enough to count an ACC. */
    private function allRowText(ProviderBillingInvoiceBatch $batch): string
    {
        $zip = new ZipArchive;
        $zip->open($this->absolutePath($batch));

        $text = '';
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $inner = new ZipArchive;
            $temporary = tempnam(sys_get_temp_dir(), 'wb-');
            file_put_contents($temporary, (string) $zip->getFromIndex($i));
            if ($inner->open($temporary) === true) {
                for ($j = 0; $j < $inner->numFiles; $j++) {
                    $text .= (string) $inner->getFromIndex($j);
                }
                $inner->close();
            }
            @unlink($temporary);
        }
        $zip->close();

        return $text;
    }

    /** One named workbook inside the archive, loaded back as a spreadsheet. */
    private function sheetNamed(ProviderBillingInvoiceBatch $batch, string $entryName): Worksheet
    {
        $zip = new ZipArchive;
        $zip->open($this->absolutePath($batch));
        $bytes = $zip->getFromName($entryName);
        $zip->close();

        if ($bytes === false) {
            throw new AssertionFailedError("the archive has no {$entryName}");
        }

        $temporary = (string) tempnam(sys_get_temp_dir(), 'wb-').'.xlsx';
        file_put_contents($temporary, $bytes);

        $sheet = IOFactory::createReader('Xlsx')->load($temporary)->getActiveSheet();
        @unlink($temporary);

        return $sheet;
    }

    /**
     * Every data row of one workbook, as a list of its seven cells.
     *
     * @return list<list<string>>
     */
    private function rowsOf(ProviderBillingInvoiceBatch $batch, string $entryName): array
    {
        $sheet = $this->sheetNamed($batch, $entryName);

        $rows = [];
        for ($line = 2; $line <= $sheet->getHighestRow(); $line++) {
            $cells = [];
            for ($column = 1; $column <= 7; $column++) {
                $cells[] = (string) $sheet->getCell([$column, $line])->getValue();
            }
            $rows[] = $cells;
        }

        return $rows;
    }

    /** The first workbook inside the archive, loaded back as a spreadsheet. */
    private function firstSheet(ProviderBillingInvoiceBatch $batch): Worksheet
    {
        $zip = new ZipArchive;
        $zip->open($this->absolutePath($batch));
        $temporary = (string) tempnam(sys_get_temp_dir(), 'wb-').'.xlsx';
        file_put_contents($temporary, (string) $zip->getFromIndex(0));
        $zip->close();

        $sheet = IOFactory::createReader('Xlsx')->load($temporary)->getActiveSheet();
        @unlink($temporary);

        return $sheet;
    }

    private function entity(string $name, int $classificationId): Entity
    {
        $entity = new Entity;
        $entity->forceFill(['name' => $name, 'classification_id' => $classificationId])->save();

        return $entity;
    }

    private function account(
        string $acc,
        ?int $classificationId,
        ?int $entityId,
        ?string $financialStatus = null,
    ): StarlinkAccount {
        $account = StarlinkAccount::createWithNumber([
            'account_number' => 'N'.substr(md5($acc), 0, 6),
            'acc_number' => $acc,
            'device_type' => 'standard',
        ]);
        // financial_status is a SENSITIVE_FIELD and deliberately not
        // mass-assignable, so it is force-filled like the rest of that group.
        $account->forceFill([
            'classification_id' => $classificationId,
            'entity_id' => $entityId,
            'financial_status' => $financialStatus,
        ])->save();

        return $account->refresh();
    }

    private function entryFor(StarlinkAccount $account, string $paidOn): ProviderBillingEntry
    {
        return $this->entry([
            'paid_on' => $paidOn,
            'acc_snapshot' => $account->acc_number,
            'starlink_account_id' => $account->id,
        ]);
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
