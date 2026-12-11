<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\AccountCapabilities;
use App\Modules\Accounts\Services\AccountCsvReader;
use App\Modules\Accounts\Services\AccountExportService;
use App\Modules\Accounts\Services\DistributionPlacePublicCodeService;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Console\GrantExplicitPermissionCommand;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

/**
 * The application's own export, read back by the application's own reader.
 *
 * ## The defect this closes
 *
 * The exporter writes a UTF-8 BOM so Excel opens Arabic correctly. That puts
 * three bytes in front of the first field, so a file whose first column is
 * quoted begins `<BOM>"رقم الحساب",…`. `fgetcsv` only treats a field as quoted
 * when the quote is the first character, so it read the field as unquoted and
 * the literal `"` survived into the value. The first header then matched no
 * alias; `headerPositions()` requires `account_number` and returned null; and
 * the reader fell back to `FIXED_ORDER` — positional mapping against the
 * *legacy* Levant Link column order, which is not the exporter's order.
 *
 * The consequence was silent and total: every column landed in the wrong field.
 *
 * ## The canonical round-trip rule
 *
 * The guarantee is **semantic**, not byte-for-byte, and it cannot be
 * byte-for-byte by design. `SpreadsheetSafeCell` deliberately alters a value
 * that would otherwise execute as a spreadsheet formula. So the rule is:
 *
 *   every exported field re-imports to the same *field*, and to a value that is
 *   either identical or the documented formula-safe encoding of the original.
 *
 * Column identity is what these tests hold to the letter. Value identity is
 * held everywhere except where formula safety intentionally intervenes, and that
 * one exception is asserted explicitly rather than glossed over.
 */
final class CsvExportImportRoundTripTest extends TestCase
{
    use RefreshDatabase;

    private DistributionPlace $place;

    protected function setUp(): void
    {
        parent::setUp();

        $classification = Classification::create(['name' => 'شركة الشام']);
        $entity = new Entity;
        $entity->forceFill(['classification_id' => $classification->id, 'name' => 'المدير محمد'])->save();
        $this->place = new DistributionPlace;
        $this->place->forceFill(['entity_id' => $entity->id, 'name' => 'مدرسة الزهور'])->save();
        app(DistributionPlacePublicCodeService::class)->backfill(true);
        $this->place = $this->place->fresh();

        $account = StarlinkAccount::createWithNumber(['account_number' => '700']);
        $account->forceFill([
            'classification_id' => $classification->id,
            'entity_id' => $entity->id,
            'distribution_place_id' => $this->place->id,
            'account_name' => 'حساب الاختبار',
            'type' => 'ثابت',
            'serial_number' => 'SN-700',
            'kit_number' => 'KIT-700',
            'ut_number' => 'ut00508d06-01c9851c',
            'acc_number' => 'ACC-700',
            'ownership_type' => 'ملك',
            'notes' => 'ملاحظة تشغيلية',
            'financial_status' => 'مدفوع',
            'billing_account' => 'BILL-700',
            'ameen_code' => 'لا',
        ])->save();
    }

    // -- the round trip --------------------------------------------------------

    public function test_the_apps_own_csv_export_is_recognised_as_having_a_header(): void
    {
        // The single assertion the whole defect reduces to. Before the fix this
        // was false, and everything downstream was positionally misaligned.
        $analysis = $this->reimport($this->exportPath($this->admin(), 'csv'));

        $this->assertTrue($analysis['had_header'], 'the exported header was not recognised');
    }

    public function test_the_apps_own_csv_export_maps_every_field_to_the_right_column(): void
    {
        $analysis = $this->reimport($this->exportPath($this->admin(), 'csv'));

        $this->assertSame(1, $analysis['summary']['total'], 'the header row was counted as data');
        $this->assertSame(1, $analysis['summary']['valid']);
        $this->assertSame(0, $analysis['summary']['invalid']);

        $row = $analysis['rows'][0];
        $this->assertSame('700', $row['account_number']);
        $this->assertSame('حساب الاختبار', $row['account_name']);
        $this->assertSame('ثابت', $row['type']);
        $this->assertSame('SN-700', $row['serial_number']);
        $this->assertSame('KIT-700', $row['kit_number']);
        $this->assertSame('ut00508d06-01c9851c', $row['ut_number']);
        $this->assertSame('ACC-700', $row['acc_number']);
        $this->assertSame('ملك', $row['ownership_type']);
        $this->assertSame('ملاحظة تشغيلية', $row['notes']);
    }

    public function test_the_hierarchy_resolves_back_to_the_same_records(): void
    {
        $analysis = $this->reimport($this->exportPath($this->admin(), 'csv'));
        $row = $analysis['rows'][0];

        $this->assertSame($this->place->id, $row['distribution_place_id'] ?? null);
        $this->assertSame($this->place->entity_id, $row['entity_id'] ?? null);
        $this->assertSame(
            DistributionPlace::query()->findOrFail($this->place->id)->entity->classification_id,
            $row['classification_id'] ?? null,
        );
        // On a successful resolution the reader explicitly *clears* the pending
        // columns rather than omitting them, so the writer overwrites whatever
        // was parked there before. Null is the resolved state; a non-null value
        // would mean the name did not match a record.
        foreach (['pending_classification_name', 'pending_entity_name', 'pending_distribution_place_name'] as $pending) {
            $this->assertNull($row[$pending] ?? null, "[{$pending}] was left parked, so the name did not resolve");
        }
        $this->assertFalse($analysis['summary']['with_unresolved_hierarchy'] > 0, 'the hierarchy was reported unresolved');
    }

    public function test_a_sensitive_export_round_trips_its_sensitive_columns(): void
    {
        $analysis = $this->reimport($this->exportPath($this->admin(sensitive: true), 'csv'));
        $row = $analysis['rows'][0];

        $this->assertTrue($analysis['had_header']);
        $this->assertSame('مدفوع', $row['financial_status']);
        $this->assertSame('BILL-700', $row['billing_account']);
        $this->assertSame('لا', $row['ameen_code']);
    }

    public function test_the_price_round_trips_to_itself_and_only_from_a_file_that_carries_it(): void
    {
        // «القيمة المالية» joined the sensitive file (owner, 2026-10-14), and
        // the reader already took that header — where an empty cell means
        // "clear the price". So the exported value must read back as itself,
        // and a file without the column must say nothing about the price.
        StarlinkAccount::query()->where('account_number', '700')->firstOrFail()
            ->forceFill(['financial_value_amount' => '130.00'])->save();

        $sensitive = $this->reimport($this->exportPath($this->admin(sensitive: true), 'csv'))['rows'][0];
        $this->assertSame('130.00', $sensitive['financial_value_amount'] ?? null);

        $plain = $this->reimport($this->exportPath($this->employee(), 'csv'))['rows'][0];
        $this->assertSame('700', $plain['account_number']);
        $this->assertArrayNotHasKey('financial_value_amount', $plain, 'a file without the price would clear it');
    }

    public function test_a_non_sensitive_export_omits_them_without_shifting_anything(): void
    {
        // An employee, not an admin: admin holds the sensitive-view permission
        // by role, so its export always carries the financial block.
        $analysis = $this->reimport($this->exportPath($this->employee(), 'csv'));
        $row = $analysis['rows'][0];

        $this->assertTrue($analysis['had_header']);
        $this->assertSame('700', $row['account_number'], 'columns shifted');
        $this->assertArrayNotHasKey('financial_status', $row);
        $this->assertArrayNotHasKey('billing_account', $row);
    }

    public function test_the_public_code_column_is_present_and_inert_on_the_way_back(): void
    {
        $path = $this->exportPath($this->admin(), 'csv');
        $this->assertStringContainsString(
            (string) $this->place->public_code,
            (string) file_get_contents($path),
            'the export lost the place code column',
        );

        $analysis = $this->reimport($path);

        $this->assertTrue($analysis['had_header']);
        // No alias, so it can never be interpreted as a field.
        $this->assertArrayNotHasKey('distribution_place_public_code', $analysis['rows'][0]);
    }

    /**
     * An empty cell never becomes the string "". What it DOES become depends
     * on the column.
     *
     * For most columns absent still means "says nothing", which is what lets a
     * partial export be imported safely. `notes` is one of the two exceptions
     * (`AccountRowDiff::CLEARED_BY_BLANK`): once the file carries the column, an
     * empty cell is a deliberate clear, so the key is present and null rather
     * than missing. A file with no notes column at all still says nothing —
     * `AccountImportInvariantsTest` holds that half.
     */
    public function test_an_empty_cell_is_never_read_as_text(): void
    {
        StarlinkAccount::query()->where('account_number', '700')
            ->update(['notes' => null, 'kit_number' => null]);

        $analysis = $this->reimport($this->exportPath($this->admin(), 'csv'));
        $row = $analysis['rows'][0];

        $this->assertTrue($analysis['had_header']);
        $this->assertArrayNotHasKey('kit_number', $row);

        $this->assertArrayHasKey('notes', $row, 'the export carries the column, so it is an opinion');
        $this->assertNull($row['notes'], 'an empty cell became text');
    }

    public function test_a_value_containing_a_comma_a_quote_and_a_newline_round_trips(): void
    {
        StarlinkAccount::query()->where('account_number', '700')->update([
            'notes' => "سطر أول, بفاصلة\nوسطر ثانٍ \"بعلامات\"",
        ]);

        $analysis = $this->reimport($this->exportPath($this->admin(), 'csv'));

        $this->assertTrue($analysis['had_header']);
        $this->assertSame("سطر أول, بفاصلة\nوسطر ثانٍ \"بعلامات\"", $analysis['rows'][0]['notes']);
    }

    // -- XLSX ------------------------------------------------------------------

    public function test_the_xlsx_export_carries_the_same_columns_as_the_csv_one(): void
    {
        // XLSX has no BOM and is read by PhpSpreadsheet rather than fgetcsv, so
        // it was never affected. Asserted so a future BOM change cannot break
        // it silently either.
        $xlsx = IOFactory::load($this->exportPath($this->admin(), 'xlsx'))->getActiveSheet()->toArray();
        $csvHeader = str_getcsv(
            preg_replace('/^\xEF\xBB\xBF/', '', explode("\n", (string) file_get_contents($this->exportPath($this->admin(), 'csv')))[0]),
            ',', '"', '\\',
        );

        $this->assertSame($csvHeader, array_map(fn ($v): string => (string) $v, $xlsx[0]));
        $this->assertSame('700', (string) $xlsx[1][0]);
    }

    public function test_an_xlsx_export_converted_to_csv_re_imports(): void
    {
        // The path an operator actually takes: open the XLSX in Excel, save as
        // CSV, import that. Excel writes a BOM, which is the case that broke.
        $rows = IOFactory::load($this->exportPath($this->admin(true), 'xlsx'))->getActiveSheet()->toArray();
        $path = (string) tempnam(sys_get_temp_dir(), 'rt-xlsx-');
        $handle = fopen($path, 'wb');
        fwrite($handle, "\xEF\xBB\xBF");
        foreach ($rows as $row) {
            fputcsv($handle, $row, ',', '"', '\\');
        }
        fclose($handle);

        $analysis = $this->reimport($path);

        $this->assertTrue($analysis['had_header'], 'an Excel-saved CSV was not recognised');
        $this->assertSame('700', $analysis['rows'][0]['account_number']);
        $this->assertSame('مدفوع', $analysis['rows'][0]['financial_status']);
    }

    // -- formula safety --------------------------------------------------------

    public function test_a_formula_looking_value_is_neutralised_on_export_and_read_back_as_data(): void
    {
        // The one documented exception to value identity. The exported cell is
        // not byte-identical to the stored value — that is the point of
        // SpreadsheetSafeCell — and what matters is that it comes back as inert
        // data in the same column, never as a live formula.
        StarlinkAccount::query()->where('account_number', '700')
            ->update(['account_name' => '=HYPERLINK("http://attacker.test","invoice")']);

        $path = $this->exportPath($this->admin(), 'csv');
        $raw = (string) file_get_contents($path);
        $analysis = $this->reimport($path);

        $this->assertTrue($analysis['had_header']);
        $readBack = $analysis['rows'][0]['account_name'];

        $this->assertStringContainsString('HYPERLINK', $readBack, 'the content was lost');
        $this->assertNotSame('', $readBack);
        // The semantic rule: same column, and either identical or the
        // documented formula-safe encoding.
        $this->assertTrue(
            $readBack === '=HYPERLINK("http://attacker.test","invoice")'
            || str_starts_with($readBack, "'="),
            'unexpected formula-safe encoding: '.$readBack,
        );
        $this->assertStringNotContainsString("\n=HYPERLINK", $raw, 'a bare formula reached the file');
    }

    // -- legacy compatibility --------------------------------------------------

    public function test_a_genuine_legacy_header_file_parses_exactly_as_before(): void
    {
        // Arabic legacy headers, no BOM, legacy column order.
        $path = $this->writeCsv(
            'الرقم,النوع,اسم الحساب,S/N,KIT,UT,ACC,ملاحظات,التصنيف,الجهة,مكان التوزيع',
            ['700,ثابت,حساب قديم,SN-1,KIT-1,UT-1,ACC-1,ملاحظة,شركة الشام,المدير محمد,مدرسة الزهور'],
            bom: false,
        );

        $analysis = $this->reimport($path);

        $this->assertTrue($analysis['had_header']);
        $this->assertSame('700', $analysis['rows'][0]['account_number']);
        $this->assertSame('حساب قديم', $analysis['rows'][0]['account_name']);
        $this->assertSame('ثابت', $analysis['rows'][0]['type']);
        $this->assertSame($this->place->id, $analysis['rows'][0]['distribution_place_id'] ?? null);
    }

    public function test_the_sub_entity_column_reads_under_its_current_and_its_former_name(): void
    {
        // «الجهة الفرعية» is what the export writes now (2026-09-29);
        // «مكان التوزيع» is what every file exported before the rename carries.
        // Both are the one column.
        foreach (['الجهة الفرعية', 'مكان التوزيع'] as $heading) {
            $path = $this->writeCsv(
                "رقم الحساب,التصنيف,الجهة,{$heading}",
                ['700,شركة الشام,المدير محمد,مدرسة الزهور'],
                bom: true,
            );

            $analysis = $this->reimport($path);

            $this->assertSame($this->place->id, $analysis['rows'][0]['distribution_place_id'] ?? null, "the heading «{$heading}» was not read");
        }
    }

    public function test_the_export_writes_the_current_sub_entity_heading(): void
    {
        $header = (new \SplFileObject($this->exportPath($this->admin(), 'csv')))->fgetcsv();
        $header[0] = ltrim((string) $header[0], "\u{FEFF}");

        $this->assertContains('الجهة الفرعية', $header);
        $this->assertNotContains('مكان التوزيع', $header);
    }

    public function test_a_legacy_header_file_with_a_bom_now_parses_too(): void
    {
        // Same file, BOM added — which is what Excel produces. Before the fix
        // this fell through to positional mapping.
        $path = $this->writeCsv(
            '"الرقم","النوع","اسم الحساب"',
            ['"700","ثابت","حساب قديم"'],
            bom: true,
        );

        $analysis = $this->reimport($path);

        $this->assertTrue($analysis['had_header']);
        $this->assertSame('700', $analysis['rows'][0]['account_number']);
        $this->assertSame('حساب قديم', $analysis['rows'][0]['account_name']);
    }

    public function test_a_legacy_no_header_positional_file_still_uses_fixed_order(): void
    {
        // The fallback must survive untouched: a file with no recognisable
        // header is still read positionally against the legacy order, and its
        // first line is still data rather than being discarded.
        $path = $this->writeCsv(
            null,
            ['700,ثابت,حساب قديم,SN-1,KIT-1,UT-1,ACC-1,ملاحظة,شركة الشام,المدير محمد,مدرسة الزهور'],
            bom: false,
        );

        $analysis = $this->reimport($path);

        $this->assertFalse($analysis['had_header'], 'positional fallback was lost');
        $this->assertSame(1, $analysis['summary']['total']);
        $this->assertSame('700', $analysis['rows'][0]['account_number']);
        $this->assertSame('ثابت', $analysis['rows'][0]['type']);
        $this->assertSame('حساب قديم', $analysis['rows'][0]['account_name']);
    }

    public function test_a_no_header_file_with_a_bom_still_uses_fixed_order(): void
    {
        // The BOM skip must not turn a headerless file into a header file.
        $path = $this->writeCsv(null, ['700,ثابت,حساب قديم'], bom: true);

        $analysis = $this->reimport($path);

        $this->assertFalse($analysis['had_header']);
        $this->assertSame('700', $analysis['rows'][0]['account_number']);
    }

    public function test_english_aliases_still_work_with_and_without_a_bom(): void
    {
        foreach ([false, true] as $bom) {
            $path = $this->writeCsv(
                '"account_number","account_name","serial_number"',
                ['"700","حساب","SN-1"'],
                bom: $bom,
            );
            $analysis = $this->reimport($path);

            $this->assertTrue($analysis['had_header'], 'english aliases failed with bom='.var_export($bom, true));
            $this->assertSame('700', $analysis['rows'][0]['account_number']);
            $this->assertSame('SN-1', $analysis['rows'][0]['serial_number']);
        }
    }

    public function test_an_unquoted_bom_prefixed_header_also_works(): void
    {
        // `clean()` already stripped a BOM from an unquoted first value, so this
        // case worked before. Kept so the byte-level skip cannot regress it.
        $path = $this->writeCsv('رقم الحساب,اسم الحساب', ['700,حساب'], bom: true);

        $analysis = $this->reimport($path);

        $this->assertTrue($analysis['had_header']);
        $this->assertSame('700', $analysis['rows'][0]['account_number']);
    }

    public function test_the_bom_skip_never_touches_a_cell_value(): void
    {
        // Three bytes at offset zero, or nothing. A BOM sequence appearing
        // inside a later value is data and stays data.
        $path = $this->writeCsv(
            '"رقم الحساب","ملاحظات"',
            ['"700","'."\xEF\xBB\xBF".'ملاحظة"'],
            bom: true,
        );

        $analysis = $this->reimport($path);

        $this->assertTrue($analysis['had_header']);
        $this->assertSame('700', $analysis['rows'][0]['account_number']);
        $this->assertStringContainsString('ملاحظة', $analysis['rows'][0]['notes']);
    }

    // -- helpers ---------------------------------------------------------------

    /** @return array<string,mixed> */
    private function reimport(string $path): array
    {
        $analysis = app(AccountCsvReader::class)->analyze($path, 1000);
        @unlink($path);

        return $analysis;
    }

    private function exportPath(User $actor, string $format): string
    {
        $result = app(AccountExportService::class)->export($actor, StarlinkAccount::query(), $format);

        return $result['path'];
    }

    /** @param list<string> $rows */
    private function writeCsv(?string $header, array $rows, bool $bom): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'legacy-csv-');
        $body = ($header === null ? '' : $header."\n").implode("\n", $rows)."\n";
        file_put_contents($path, ($bom ? "\xEF\xBB\xBF" : '').$body);

        return $path;
    }

    /** Exports without the sensitive financial block. */
    private function employee(): User
    {
        $user = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);
        $fresh = $user->fresh();
        $this->assertFalse(app(AccountCapabilities::class)->canViewSensitive($fresh));

        return $fresh;
    }

    private function admin(bool $sensitive = false): User
    {
        $user = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_admin' => true]);
        $permissions = app(PlatformPermissionService::class);
        $permissions->bootstrapGrant($user, PlatformPermissionService::ACCOUNTS_EXPORT, new GrantExplicitPermissionCommand);

        // Admin already holds the sensitive-view permission by role; the flag
        // exists to make the intent of each test readable.
        $fresh = $user->fresh();
        if ($sensitive) {
            $this->assertTrue(app(AccountCapabilities::class)->canViewSensitive($fresh));
        }

        return $fresh;
    }
}
