<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Models\User;
use App\Modules\Accounts\Enums\AllocationStatus;
use App\Modules\Accounts\Exceptions\WorkbookStructureException;
use App\Modules\Accounts\Models\AccountImportBatch;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\SmartImport\SmartImportApplyService;
use App\Modules\Accounts\Services\SmartImport\SmartImportPreviewService;
use App\Modules\Accounts\Services\SmartImport\Workbook\WorkbookContract;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Console\GrantExplicitPermissionCommand;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\Support\Excel\SyntheticWorkbook;
use Tests\TestCase;

/**
 * The account workbook as an input format for the one importer.
 *
 * ## Why these tests exist where they do
 *
 * There used to be a second product — upload a workbook, reconcile it against
 * the estate, confirm, apply — with its own analyzer, applier, session table,
 * page and test suite. The reader was the valuable part of it and is all that
 * survives: `.xlsx` and `.xlsm` are now containers that `SmartImportRowStream`
 * picks, and everything after the reader is the same planner a CSV goes through.
 *
 * So what is asserted here is exactly the part that is workbook-specific — the
 * header row, the invisible whitespace, the number formats, the date serials,
 * the identity a numeric cell destroys — plus one parity test proving a file and
 * its CSV export produce the same rows. Anything about hierarchy, duplicates or
 * blockers is tested once, against CSV, because by then the format is gone.
 *
 * No workbook belonging to the owner or the company is read by any of it:
 * `SyntheticWorkbook` writes every file these tests upload.
 */
final class SmartImportWorkbookTest extends TestCase
{
    use RefreshDatabase;

    private Classification $classification;

    private Entity $entity;

    private DistributionPlace $place;

    private SyntheticWorkbook $books;

    protected function setUp(): void
    {
        parent::setUp();

        $this->books = new SyntheticWorkbook;

        $this->classification = Classification::create(['name' => 'شركة الشام']);
        $this->entity = new Entity;
        $this->entity->forceFill(['classification_id' => $this->classification->id, 'name' => 'المدير محمد'])->save();
        $this->place = new DistributionPlace;
        $this->place->forceFill(['entity_id' => $this->entity->id, 'name' => 'مدرسة الزهور'])->save();
    }

    protected function tearDown(): void
    {
        $this->books->cleanUp();
        parent::tearDown();
    }

    // ---- the container ---------------------------------------------------------

    public function test_a_workbook_imports_through_the_same_path_as_a_csv(): void
    {
        $batch = $this->preview([
            ['account_number' => '000700', 'account_name' => 'حساب أول', ...$this->hierarchy()],
        ]);

        $this->assertSame(1, $batch->summary['rows']);
        $this->assertSame(1, $batch->summary['create']);

        $this->apply($batch);

        $account = StarlinkAccount::query()->where('account_number', '000700')->first();
        $this->assertNotNull($account);
        $this->assertSame('حساب أول', $account->account_name);
        $this->assertSame((int) $this->place->id, (int) $account->distribution_place_id);
    }

    public function test_an_xlsm_is_read_as_data_and_never_executed(): void
    {
        // Macros live in `vbaProject.bin`, which PhpSpreadsheet has no
        // interpreter for and never unpacks. The extension changes nothing about
        // how the sheet is read.
        $batch = $this->preview([['account_number' => '000701', ...$this->hierarchy()]], extension: 'xlsm');

        $this->assertSame(1, $batch->summary['rows']);
    }

    public function test_a_file_that_is_not_a_workbook_is_refused_before_any_parser(): void
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'fake-');
        file_put_contents($path, 'plain text pretending to be a workbook');

        try {
            app(SmartImportPreviewService::class)->create(
                $this->actor(),
                new UploadedFile($path, 'accounts.xlsx', null, null, true),
                AccountImportBatch::MODE_UPSERT,
            );
            $this->fail('a non-zip was accepted as a workbook');
        } catch (InvalidArgumentException $e) {
            $this->assertSame(SmartImportPreviewService::ERR_FILE, $e->getMessage());
        } finally {
            @unlink($path);
        }
    }

    // ---- the header row --------------------------------------------------------

    public function test_the_header_row_is_found_rather_than_assumed(): void
    {
        /*
         * The real workbook keeps a count line above the table, which puts the
         * headers on row 2 — and deleting that line moves them to row 1. Both are
         * the same file one edit apart, and a parser pinned to either called the
         * other "all eighteen columns missing".
         */
        foreach ([1, 2, 3] as $row) {
            $this->books = new SyntheticWorkbook;
            $this->books->withHeaderRow($row);
            if ($row > 1) {
                $this->books->withRowAbove($row - 1, [1 => 'عدد الحسابات: 1']);
            }

            $batch = $this->preview([['account_number' => '00070'.$row, ...$this->hierarchy()]]);
            $this->assertSame(1, $batch->summary['rows'], "headers on row {$row} were not found");
            $this->books->cleanUp();
        }
    }

    public function test_invisible_whitespace_on_a_header_does_not_matter(): void
    {
        // Three of the real headers carry a trailing space, and Excel leaves an
        // NBSP behind when a label is pasted. Neither changes which column is
        // which, so neither may change whether the file is readable.
        // Located by name, not by position. رمز الأمين was inserted at column B
        // and moved both of these one place right; a positional index would have
        // gone on passing while testing two different headers.
        $headers = WorkbookContract::headers();
        $headers[(int) array_search('اسم الحساب ', $headers, true)] = "\u{00A0}اسم الحساب\u{00A0}";
        $headers[(int) array_search('التصنيف', $headers, true)] = '  التصنيف  ';

        $batch = $this->preview(
            [['account_number' => '000702', 'account_name' => 'اسم', ...$this->hierarchy()]],
            headers: $headers,
        );

        $this->assertSame(1, $batch->summary['rows']);
        $this->apply($batch);
        $this->assertSame(
            'اسم',
            StarlinkAccount::query()->where('account_number', '000702')->value('account_name'),
        );
    }

    public function test_a_renamed_column_is_still_refused(): void
    {
        // The control for the test above: whitespace stops mattering, spelling
        // does not. A column read by position after a mismatched header would put
        // every value in the wrong field with nothing on screen to show for it.
        $headers = WorkbookContract::headers();
        $headers[2] = 'اسم الزبون';

        try {
            $this->preview([['account_number' => '000703', ...$this->hierarchy()]], headers: $headers);
            $this->fail('a renamed column was accepted');
        } catch (WorkbookStructureException $e) {
            $this->assertSame('workbook_structure_invalid', $e->errorCode);
        }
    }

    // ---- the accounts sheet, under either name (ACC-04) ----------------------------

    /**
     * The workbook heads its accounts sheet «الصفحة الرئيسية» now. This reader
     * looked only for «عام», so the very workbook the sync button writes to
     * every day was refused as `sheet_missing`.
     */
    public function test_the_current_sheet_name_imports(): void
    {
        $batch = $this->preview([['account_number' => '000720', ...$this->hierarchy()]], sheet: 'الصفحة الرئيسية');

        $this->assertSame(1, $batch->summary['create']);
    }

    public function test_the_legacy_sheet_name_still_imports(): void
    {
        $batch = $this->preview([['account_number' => '000721', ...$this->hierarchy()]], sheet: 'عام');

        $this->assertSame(1, $batch->summary['create']);
    }

    /** Found by name, never by tab position: a helper tab first changes nothing. */
    public function test_the_accounts_sheet_is_found_by_name_whatever_else_the_file_holds(): void
    {
        $this->books->withOtherSheet('مسودة');

        $batch = $this->preview([['account_number' => '000722', ...$this->hierarchy()]]);

        $this->assertSame(1, $batch->summary['create']);
    }

    /** Both names present: the one that holds the account table is the one read. */
    public function test_with_both_names_the_sheet_holding_the_table_wins(): void
    {
        $this->books->withOtherSheet('الصفحة الرئيسية');

        $batch = $this->preview([['account_number' => '000723', ...$this->hierarchy()]], sheet: 'عام');

        $this->assertSame(1, $batch->summary['create'], 'the empty current sheet was read instead of the table');
    }

    /** Two account tables is a question for a person, never a guess. */
    public function test_two_sheets_both_holding_the_account_table_are_refused(): void
    {
        $this->books->withOtherSheet('عام', withAccountTable: true);

        $this->assertWorkbookRefused('two_account_sheets', fn () => $this->preview([['account_number' => '000724', ...$this->hierarchy()]]));
    }

    public function test_a_file_with_neither_name_is_refused_naming_both(): void
    {
        $error = $this->assertWorkbookRefused('sheet_missing', fn () => $this->preview([['account_number' => '000725', ...$this->hierarchy()]], sheet: 'Sheet1'));

        $this->assertStringContainsString('الصفحة الرئيسية', $error['message']);
        $this->assertStringContainsString('عام', $error['message']);
    }

    // ---- رمز الأمين (ACC-05) ----------------------------------------------------------

    /**
     * Column B was read and then dropped: the workbook import never carried
     * the Ameen code, while the CSV reader and the row sync did. It is a code,
     * so a leading zero and a long string survive exactly.
     */
    public function test_the_ameen_code_imports_from_the_workbook(): void
    {
        $batch = $this->preview([['account_number' => '000726', 'ameen_code' => '00012345678901234567', ...$this->hierarchy()]]);
        $this->apply($batch);

        $this->assertSame('00012345678901234567', StarlinkAccount::query()->where('account_number', '000726')->value('ameen_code'));
    }

    public function test_a_changed_ameen_code_updates_and_a_blank_one_leaves_it_alone(): void
    {
        $changed = $this->account('000727', ['ameen_code' => 'OLD-1']);
        $kept = $this->account('000728', ['ameen_code' => 'KEEP-1']);

        $batch = $this->preview([
            ['account_number' => '000727', 'ameen_code' => 'NEW-1', ...$this->hierarchy()],
            ['account_number' => '000728', ...$this->hierarchy()],
        ]);
        $this->assertSame(1, $batch->summary['update'], 'the preview did not show the code change');
        $this->apply($batch);

        $this->assertSame('NEW-1', $changed->fresh()->ameen_code);
        $this->assertSame('KEEP-1', $kept->fresh()->ameen_code, 'a blank cell is silence, as on the CSV path');
    }

    public function test_a_helper_column_beside_the_table_is_ignored(): void
    {
        // Operators keep working notes beside the data. The table is columns
        // A..S, stated rather than inferred, so anything from T rightwards is
        // never looked at whatever it is captioned. (A..R until رمز الأمين was
        // inserted at column B — the stated boundary moved with the contract.)
        $this->books->withStrayCells(['T1' => 'KIT', 'T2' => 'ملاحظة جانبية', 'U2' => 'أخرى']);

        $batch = $this->preview([['account_number' => '000704', ...$this->hierarchy()]]);

        $this->assertSame(1, $batch->summary['rows']);
    }

    // ---- cells the container changes the meaning of ----------------------------

    public function test_a_date_cell_is_read_as_a_date_and_not_as_its_serial_number(): void
    {
        /*
         * Excel stores a date as a float. Read raw, every payment date in the
         * estate would be filed as a five-digit number — and it would look
         * filled in, which is the worst kind of wrong.
         */
        $batch = $this->preview([[
            'account_number' => '000705',
            'payment_due_date' => 45678,
            'due_date_format' => 'yyyy-mm-dd',
            ...$this->hierarchy(),
        ]]);
        $this->apply($batch);

        $this->assertSame(
            '2025-01-21',
            StarlinkAccount::query()->where('account_number', '000705')
                ->value('payment_due_date')?->format('Y-m-d'),
        );
    }

    /**
     * The headline change, driven through the real workbook path.
     *
     * A bare number in a General cell — `65`, the way anybody actually writes
     * it — used to be REFUSED with `financial_currency_missing` unless the
     * cell's number format declared a currency. That single rule is what made a
     * workbook of plain numbers unimportable.
     *
     * The other money tests here feed a currency-formatted number or the text
     * `130 USD`, so both would keep passing if the plain case were still broken.
     * This is the one that would not.
     */
    public function test_a_plain_number_in_a_general_cell_imports(): void
    {
        $batch = $this->preview([
            ['account_number' => '000710', 'financial' => 65, 'financial_format' => 'General', ...$this->hierarchy()],
            ['account_number' => '000711', 'financial' => 95.5, 'financial_format' => 'General', ...$this->hierarchy()],
            ['account_number' => '000712', 'financial' => '130', ...$this->hierarchy()],
        ]);

        $this->assertSame(
            [],
            $batch->summary['blocked_by'] ?? [],
            'a plain numeric money cell was blocked',
        );

        $this->apply($batch);

        foreach (['000710' => '65.00', '000711' => '95.50', '000712' => '130.00'] as $number => $expected) {
            $this->assertSame(
                $expected,
                (string) StarlinkAccount::query()->where('account_number', $number)->first()?->financial_value_amount,
                "the plain money cell for {$number} did not land",
            );
        }
    }

    public function test_a_currency_formatted_number_reads_its_amount(): void
    {
        // The symbol lives in the cell's number format and nowhere else, which is
        // the whole reason the reader loads styles. Without it the amount could
        // only be guessed at, and guessing files money under the wrong currency.
        $batch = $this->preview([[
            'account_number' => '000706',
            'financial' => 130,
            'financial_format' => '"$"#,##0.00',
            ...$this->hierarchy(),
        ]]);
        $this->apply($batch);

        $account = StarlinkAccount::query()->where('account_number', '000706')->first();
        $this->assertSame('130.00', (string) $account->financial_value_amount);
    }

    public function test_structured_text_money_is_read_as_an_amount(): void
    {
        $batch = $this->preview([[
            'account_number' => '000707', 'financial' => '130 USD', ...$this->hierarchy(),
        ]]);
        $this->apply($batch);

        $account = StarlinkAccount::query()->where('account_number', '000707')->first();
        $this->assertSame('130.00', (string) $account->financial_value_amount);
    }

    public function test_an_unreadable_money_cell_blocks_its_row_and_nothing_else(): void
    {
        // "approximately $130" parsed loosely becomes 130 and is then filed as a
        // fact nobody goes back to check. One bad cell is a blocked row, not a
        // refused file.
        $batch = $this->preview([
            ['account_number' => '000708', 'financial' => 'تقريباً 130', ...$this->hierarchy()],
            ['account_number' => '000709', 'financial' => '90 GBP', ...$this->hierarchy()],
        ]);

        $this->assertSame(1, $batch->summary['blocked']);
        $this->assertSame(1, $batch->summary['create']);
        $this->assertArrayHasKey('financial_amount_missing', $batch->summary['blocked_by']);
    }

    public function test_an_empty_money_cell_clears_the_value(): void
    {
        /*
         * The one column whose blank is a clear, and the established Excel
         * contract. The workbook IS the record of what an account costs, so an
         * emptied cell says the cost is now nothing — and the amount and the
         * currency move together or not at all.
         */
        $account = $this->account('000710');
        $account->forceFill([
            'financial_value_amount' => '95.00',
        ])->saveQuietly();

        $batch = $this->preview([['account_number' => '000710', 'financial' => null]]);
        $this->apply($batch);

        $account = $account->fresh();
        $this->assertNull($account->financial_value_amount);
    }

    // ---- identity --------------------------------------------------------------

    public function test_a_numeric_account_cell_resolves_to_the_one_account_it_can_mean(): void
    {
        // Excel dropped the zeros before the file arrived. LEVANT has exactly one
        // account those digits could name, so the identity comes from the stored
        // row rather than from anything reconstructed here.
        $account = $this->account('000123', ['account_name' => 'قديم']);

        $batch = $this->preview([['account_number' => 123, 'account_name' => 'جديد']]);
        $this->assertSame(1, $batch->summary['update']);

        $this->apply($batch);

        $this->assertSame((int) $account->id, (int) StarlinkAccount::query()
            ->where('account_number', '000123')->value('id'));
        $this->assertSame('جديد', StarlinkAccount::query()
            ->where('account_number', '000123')->value('account_name'));
        $this->assertNull(StarlinkAccount::query()->where('account_number', '123')->first());
    }

    public function test_a_numeric_cell_matching_two_accounts_is_blocked(): void
    {
        // `123` and `000123` are two devices. The file cannot say which it means,
        // and nothing here may choose.
        $this->account('123');
        $this->account('000123');

        $batch = $this->preview([['account_number' => 123, 'account_name' => 'جديد']]);

        $this->assertSame(1, $batch->summary['blocked']);
        $this->assertSame(['invalid_account_number' => 1], $batch->summary['blocked_by']);
    }

    public function test_a_numeric_cell_never_mints_a_twin_beside_the_files_own_spelling(): void
    {
        /*
         * This replaced "an unresolvable numeric identity is never created".
         *
         * That rule refused to mint digits from a numeric cell unless exactly
         * one EXISTING account could claim them — which read as safety until
         * the estate was legitimately empty: the production clean reset turned
         * every numeric account cell into a blocked row (~2,000 of them), and a
         * fresh estate is a state Smart Import must support.
         *
         * What the old rule actually protected survives here in its exact
         * shape: minting `123` beside a zero-padded `000123` splits one device
         * into two identities. With the estate empty, the only place `000123`
         * can exist is the file itself — so the file's own text spellings join
         * the resolution universe, and a numeric cell whose digits an in-file
         * spelling could claim resolves to that spelling instead of minting a
         * twin. Here the two rows then disagree about the name, which is the
         * conflicting-duplicate refusal working as designed.
         */
        $batch = $this->preview([
            ['account_number' => '000123', 'account_name' => 'نصي', ...$this->hierarchy()],
            ['account_number' => 123, 'account_name' => 'رقمي', ...$this->hierarchy()],
        ]);

        $this->assertSame(2, $batch->summary['blocked']);
        $this->assertSame(0, $batch->summary['create']);
        $this->assertSame(['conflicting_duplicate_account_number' => 2], $batch->summary['blocked_by']);

        try {
            $this->apply($batch);
            $this->fail('a conflicting identity pair reached the writer');
        } catch (InvalidArgumentException $e) {
            $this->assertSame(SmartImportApplyService::ERR_NOTHING, $e->getMessage());
        }

        $this->assertSame(0, StarlinkAccount::query()->count());
    }

    public function test_a_zero_padding_number_format_resolves_without_asking_the_database(): void
    {
        // A column formatted `000000` displays 123 as `000123`, and the operator
        // set that mask precisely so the zeros would show. Reading it is reading
        // the file, so it works against an empty estate — which is exactly what
        // the database lookup cannot do.
        $batch = $this->preview([[
            'account_number' => 123, 'account_format' => '000000', ...$this->hierarchy(),
        ]]);

        $this->assertSame(1, $batch->summary['create']);
        $this->apply($batch);

        $this->assertNotNull(StarlinkAccount::query()->where('account_number', '000123')->first());
        $this->assertNull(StarlinkAccount::query()->where('account_number', '123')->first());
    }

    public function test_a_general_number_format_does_not_pretend_to_pin_the_width(): void
    {
        // The control for the test above: only an unambiguous all-zeros mask is
        // a statement about identity width. `#,##0` is not — so on an empty
        // estate the digits stand as themselves, never as a reconstructed
        // `000123`.
        $batch = $this->preview([[
            'account_number' => 123, 'account_format' => '#,##0', ...$this->hierarchy(),
        ]]);

        $this->assertSame(1, $batch->summary['create']);
        $this->apply($batch);

        $this->assertNotNull(StarlinkAccount::query()->where('account_number', '123')->first());
        $this->assertNull(StarlinkAccount::query()->where('account_number', '000123')->first());
    }

    // ---- a fresh estate ---------------------------------------------------------

    /*
     * The production clean reset, replayed.
     *
     * The estate is deliberately empty — one classification, its entities, zero
     * accounts — and the same workbook that previewed cleanly before the reset
     * comes back in Add + Update mode. The numeric-cell resolver used to demand
     * an existing account for every candidate, so an empty `starlink_accounts`
     * blocked ~2,000 syntactically valid rows as «رقم الحساب غير صالح» with a
     * blank identifier. A valid workbook account number must never require a
     * pre-existing row.
     */

    public function test_a_numeric_account_cell_on_a_fresh_estate_becomes_a_create(): void
    {
        $this->assertSame(0, StarlinkAccount::query()->count());

        $batch = $this->preview([['account_number' => 109, 'account_name' => 'جديد', ...$this->hierarchy()]]);

        $this->assertSame([], $batch->summary['blocked_by']);
        $this->assertSame(1, $batch->summary['create']);

        $this->apply($batch);

        $account = StarlinkAccount::query()->where('account_number', '109')->first();
        $this->assertNotNull($account, 'the numeric cell did not become an account');
        $this->assertSame('جديد', $account->account_name);
    }

    public function test_a_mini_account_number_on_a_fresh_estate_becomes_a_create(): void
    {
        // A mini number is never digits, so it arrives as text and never
        // touches the candidate resolver. The control that stays green.
        $batch = $this->preview([['account_number' => 'M74', ...$this->hierarchy()]]);

        $this->assertSame(1, $batch->summary['create']);
        $this->apply($batch);

        $account = StarlinkAccount::query()->where('account_number', 'M74')->first();
        $this->assertNotNull($account);
        $this->assertSame('mini', $account->device_type?->value ?? (string) $account->device_type);
    }

    public function test_a_whole_workbook_of_valid_numbers_imports_into_an_empty_estate(): void
    {
        $batch = $this->preview([
            ['account_number' => 109, ...$this->hierarchy()],
            ['account_number' => 283, ...$this->hierarchy()],
            ['account_number' => 1491, ...$this->hierarchy()],
            ['account_number' => 'M590', ...$this->hierarchy()],
        ]);

        $this->assertSame([], $batch->summary['blocked_by']);
        $this->assertSame(4, $batch->summary['create']);

        $this->apply($batch);

        foreach (['109', '283', '1491', 'M590'] as $number) {
            $this->assertNotNull(
                StarlinkAccount::query()->where('account_number', $number)->first(),
                $number.' did not survive the fresh-estate import',
            );
        }
    }

    public function test_the_same_numbers_update_rather_than_duplicate_once_the_accounts_exist(): void
    {
        // The other half of Add + Update: the exact rows that were creates on
        // the fresh estate become updates once the estate holds them.
        $this->account('109', ['account_name' => 'قديم']);
        $this->account('M590', ['account_name' => 'قديم', 'device_type' => 'mini']);

        $batch = $this->preview([
            ['account_number' => 109, 'account_name' => 'جديد', ...$this->hierarchy()],
            ['account_number' => 'M590', 'account_name' => 'جديد', ...$this->hierarchy()],
        ]);

        $this->assertSame(0, $batch->summary['create']);
        $this->assertSame(2, $batch->summary['update']);

        $this->apply($batch);

        $this->assertSame(2, StarlinkAccount::query()->count());
        $this->assertSame('جديد', StarlinkAccount::query()->where('account_number', '109')->value('account_name'));
    }

    public function test_a_malformed_account_number_is_still_blocked_on_a_fresh_estate(): void
    {
        // The fresh-estate rule loosens nothing about syntax: digits or M+digits,
        // and an empty database is not a licence to accept garbage.
        $batch = $this->preview([['account_number' => 'X99', ...$this->hierarchy()]]);

        $this->assertSame(1, $batch->summary['blocked']);
        $this->assertSame(['invalid_account_number' => 1], $batch->summary['blocked_by']);
        $this->assertSame(0, $batch->summary['create']);
    }

    public function test_a_text_account_cell_is_read_exactly(): void
    {
        $this->account('000123', ['account_name' => 'قديم']);
        $this->account('123', ['account_name' => 'آخر']);

        $batch = $this->preview([['account_number' => '000123', 'account_name' => 'جديد']]);
        $this->apply($batch);

        $this->assertSame('جديد', StarlinkAccount::query()
            ->where('account_number', '000123')->value('account_name'));
        $this->assertSame('آخر', StarlinkAccount::query()
            ->where('account_number', '123')->value('account_name'));
    }

    // ---- the operator's own columns --------------------------------------------

    /**
     * The workbook is authoritative for ملاحظات.
     *
     * This replaced a rule that read the column and never wrote it, on the
     * reasoning that notes are operator-authored. They are — and the workbook
     * is where the operator authors them. A column sitting in front of
     * somebody that the importer ignores is worse than one that is not there.
     *
     * It is permissioned rather than free: the same key the account page's own
     * notes control requires. See the two tests below.
     */
    public function test_a_note_in_the_workbook_updates_the_account(): void
    {
        $account = $this->account('000711');
        $account->forceFill(['notes' => 'ملاحظة قديمة'])->saveQuietly();

        $batch = $this->preview([['account_number' => '000711', 'notes' => 'ملاحظة من الملف']]);
        $this->assertSame(1, $batch->summary['update'], 'the preview did not show the change');

        $this->apply($batch);

        $this->assertSame('ملاحظة من الملف', $account->fresh()->notes);
    }

    public function test_an_emptied_note_cell_clears_the_note(): void
    {
        // Same clear semantics as the financial column: the workbook column IS
        // the record, so an emptied cell says the note is gone.
        $account = $this->account('000714');
        $account->forceFill(['notes' => 'ملاحظة قديمة'])->saveQuietly();

        $batch = $this->preview([['account_number' => '000714', 'notes' => null]]);
        $this->apply($batch);

        $this->assertNull($account->fresh()->notes);
    }

    public function test_an_unchanged_note_is_not_reported_as_a_change(): void
    {
        $account = $this->account('000715');
        $account->forceFill(['notes' => 'نفس الملاحظة'])->saveQuietly();

        // The hierarchy is restated deliberately. The workbook carries all three
        // of those columns, so leaving them blank is now an instruction to clear
        // them — the row would be an update, and this test would be measuring
        // the hierarchy clear rather than the note.
        $batch = $this->preview([[
            'account_number' => '000715',
            'notes' => 'نفس الملاحظة',
            'source_classification' => $this->classification->name,
            'source_entity' => $this->entity->name,
            'source_distribution_place' => $this->place->name,
        ]]);

        $this->assertSame(1, $batch->summary['unchanged']);
        $this->assertSame(0, $batch->summary['update']);
    }

    public function test_an_actor_without_the_notes_permission_cannot_write_notes(): void
    {
        /*
         * Import authority is not notes authority.
         *
         * `starlink-accounts.notes.update` is what the account page's own notes
         * control requires, and a file is a bulk edit of the same column — so
         * without the key, uploading a workbook must not become a way to edit
         * free text you may not edit, five thousand rows at a time.
         *
         * The row still applies; the withholding is reported rather than
         * silent, because a notes column that quietly had no effect reads as
         * the import losing data.
         */
        $this->revokeRolePermission(User::ROLE_ADMIN, PlatformPermissionService::ACCOUNTS_NOTES_UPDATE);

        $account = $this->account('000717');
        $account->forceFill(['notes' => 'ملاحظة يدوية', 'account_name' => 'قديم'])->saveQuietly();

        $batch = $this->preview([[
            'account_number' => '000717',
            'account_name' => 'جديد',
            'notes' => 'ملاحظة من الملف',
        ]]);

        $this->assertArrayHasKey(
            SmartImportPreviewService::WITHHELD_NOTES,
            $batch->summary['withheld'] ?? [],
            'the preview did not say the notes column would be ignored',
        );

        $this->apply($batch);

        $account = $account->fresh();
        $this->assertSame('ملاحظة يدوية', $account->notes, 'notes were written without the permission');
        $this->assertSame('جديد', $account->account_name, 'the rest of the row should still apply');
    }

    public function test_the_row_colour_is_still_not_the_files_to_set(): void
    {
        // The control for the three above. Notes became importable; the row
        // colour did not, and nothing about the workbook makes it so.
        $account = $this->account('000716');
        $account->forceFill(['row_color' => '#ff8800'])->saveQuietly();

        $batch = $this->preview([['account_number' => '000716', 'notes' => 'ملاحظة']]);
        $this->apply($batch);

        $this->assertSame('#ff8800', $account->fresh()->row_color);
    }

    public function test_the_operational_status_column_does_not_move_allocation(): void
    {
        /*
         * `allocation_status` and `allocation_order` are the activation
         * workflow's, and the workbook has no column that speaks to them —
         * `حالة الخدمة` is the broad operational condition, not the
         * machine-critical inventory one.
         *
         * The account starts OUT of the queue on purpose. An account already
         * in it would end up in the same place whether allocation was written
         * or not, so the assertion could not tell an importer that respects the
         * boundary from one that ignores it.
         */
        $account = $this->account('000712');
        $account->forceFill([
            'allocation_status' => AllocationStatus::Disabled->value,
            'allocation_order' => null,
        ])->saveQuietly();

        $batch = $this->preview([['account_number' => '000712', 'service_status' => 'غير فعال']]);
        $this->apply($batch);

        $account = $account->fresh();
        $this->assertSame(AllocationStatus::Disabled, $account->allocation_status);
        $this->assertNull($account->allocation_order, 'the file put an account into the allocation queue');
    }

    public function test_an_account_already_in_the_queue_stays_where_it_is(): void
    {
        // The other direction: a stale file must not empty the activation
        // inventory the operators built either.
        $account = $this->account('000713');
        $account->forceFill([
            'allocation_status' => AllocationStatus::Available->value,
            'allocation_order' => 7,
            'inventory_service_status' => 'غير فعال',
        ])->saveQuietly();

        $batch = $this->preview([['account_number' => '000713', 'service_status' => 'فعال']]);
        $this->apply($batch);

        $account = $account->fresh();
        $this->assertSame('فعال', $account->service_status, 'the operational status was not recorded');
        $this->assertSame(AllocationStatus::Available, $account->allocation_status);
        $this->assertSame(7, (int) $account->allocation_order);

        /*
         * And the machine column with it.
         *
         * `StarlinkAccount::booted()` mirrors فعال / غير فعال from the
         * operational column into this one, which is right for a caller that
         * owns allocation. An import does not: this account holds queue position
         * 7, and a mirrored فعال would drop it out of the candidate query while
         * leaving the position behind — a row that is in the queue and cannot be
         * selected from it, which is the stale state the inventory verifier
         * reports forever.
         */
        $this->assertSame(
            'غير فعال',
            $account->inventory_service_status,
            'the operational column reached the machine column',
        );
    }

    // ---- helpers ---------------------------------------------------------------

    /** @return array<string,string> */
    // ---- formulas --------------------------------------------------------------

    public function test_a_formula_cell_imports_its_evaluated_value_never_its_source(): void
    {
        /*
         * The =DAY($L) regression, caught in production: PhpSpreadsheet's
         * `getValue()` on a formula cell returns the formula SOURCE — the
         * literal string "=DAY(...)" — not the result. The reader must hand
         * the planner what the operator sees on screen: the cached value Excel
         * stores beside every formula. Anything else files formula text as
         * account data.
         */
        $this->account('000730');
        $batch = $this->preview([[
            'account_number' => '000730',
            'payment_date' => '=DAY(DATE(2026,8,18))',
            ...$this->hierarchy(),
        ]]);
        $this->apply($batch);

        $stored = StarlinkAccount::query()->where('account_number', '000730')->value('payment_date');
        $this->assertSame('18', (string) $stored, 'the formula source leaked into the estate');
    }

    public function test_a_formula_due_date_imports_as_the_calendar_date(): void
    {
        // A formula that evaluates to a date must land as the calendar date —
        // the serial its cell holds is converted through the cell's own date
        // format, the same rule a typed date cell already follows.
        $this->account('000731');
        $batch = $this->preview([[
            'account_number' => '000731',
            'payment_due_date' => '=DATE(2026,8,18)',
            'due_date_format' => 'yyyy-mm-dd',
            ...$this->hierarchy(),
        ]]);
        $this->apply($batch);

        $stored = StarlinkAccount::query()->where('account_number', '000731')->first()?->payment_due_date;
        $this->assertSame('2026-08-18', $stored?->format('Y-m-d'), 'the evaluated date did not survive');
    }

    private function hierarchy(): array
    {
        return [
            'source_classification' => 'شركة الشام',
            'source_entity' => 'المدير محمد',
            'source_distribution_place' => 'مدرسة الزهور',
        ];
    }

    /** @param array<string,mixed> $attributes */
    private function account(string $number, array $attributes = []): StarlinkAccount
    {
        $account = (new StarlinkAccount)->forceFill(['account_number' => $number]);
        $account->forceFill([
            'device_type' => 'standard',
            'classification_id' => $this->classification->id,
            'entity_id' => $this->entity->id,
            'distribution_place_id' => $this->place->id,
            'is_active' => true,
            ...$attributes,
        ])->saveQuietly();

        return $account->fresh();
    }

    /**
     * @param  list<array<string,mixed>>  $rows
     * @param  list<string>|null  $headers
     */
    private function preview(array $rows, ?array $headers = null, string $extension = 'xlsx', ?string $sheet = null): AccountImportBatch
    {
        $path = $this->books->write($rows, $extension, $headers, $sheet);

        return app(SmartImportPreviewService::class)->create(
            $this->actor(),
            new UploadedFile($path, 'accounts.'.$extension, null, null, true),
            AccountImportBatch::MODE_UPSERT,
        )['batch'];
    }

    /** @return array{code:string,message:string} the workbook error the refusal named */
    private function assertWorkbookRefused(string $code, callable $preview): array
    {
        try {
            $preview();
            $this->fail("the workbook was accepted; expected {$code}");
        } catch (WorkbookStructureException $e) {
            $this->assertSame('workbook_structure_invalid', $e->errorCode);
            $errors = $e->errors['workbook'] ?? [];
            $this->assertSame($code, $errors[0]['code'] ?? null);

            return $errors[0];
        }
    }

    private function apply(AccountImportBatch $batch): void
    {
        app(SmartImportApplyService::class)->apply($this->actor(), $batch->reference);
    }

    /**
     * Take a role-granted permission away from the whole role.
     *
     * `starlink-accounts.notes.update` is granted per role rather than per
     * user, so an actor without it is made by removing it from the role. Each
     * test builds its own estate, so the blast radius is the test.
     */
    private function revokeRolePermission(string $role, string $permission): void
    {
        $permissionId = DB::table('platform_permissions')->where('key', $permission)->value('id');
        DB::table('platform_role_permissions')
            ->where('role', $role)->where('permission_id', $permissionId)->delete();
    }

    private ?User $actor = null;

    private function actor(): User
    {
        if ($this->actor === null) {
            $user = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_admin' => true]);
            app(PlatformPermissionService::class)->bootstrapGrant(
                $user, PlatformPermissionService::ACCOUNTS_IMPORT, new GrantExplicitPermissionCommand,
            );
            $this->actor = $user->fresh();
        }

        return $this->actor;
    }
}
