<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\Accounts\Services\AccountCsvReader;
use App\Modules\Accounts\Services\AccountExportService;
use App\Modules\Accounts\Services\DistributionPlacePublicCodeService;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Console\GrantExplicitPermissionCommand;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use ReflectionClass;
use Tests\TestCase;

/**
 * The export decision, asserted.
 *
 * The full export gains a code column *beside* the place name. The restricted
 * sixteen-column projection a Classification Supervisor receives is unchanged —
 * a seventeenth field there is a product decision, not a side effect of adding
 * an identifier.
 */
final class DistributionPlacePublicCodeExportTest extends TestCase
{
    use RefreshDatabase;

    private Classification $mine;

    private DistributionPlace $place;

    protected function setUp(): void
    {
        parent::setUp();

        $this->mine = Classification::create(['name' => 'شركة الشام']);
        $entity = new Entity;
        $entity->forceFill(['classification_id' => $this->mine->id, 'name' => 'المدير محمد'])->save();
        $this->place = new DistributionPlace;
        $this->place->forceFill(['entity_id' => $entity->id, 'name' => 'مدرسة الزهور'])->save();

        app(DistributionPlacePublicCodeService::class)->backfill(true);
        $this->place = $this->place->fresh();

        $account = StarlinkAccount::createWithNumber(['account_number' => '700']);
        $account->forceFill([
            'classification_id' => $this->mine->id,
            'entity_id' => $entity->id,
            'distribution_place_id' => $this->place->id,
        ])->save();
    }

    public function test_the_full_export_carries_the_place_code_beside_the_place_name(): void
    {
        $rows = $this->rows($this->admin());
        $header = $rows[0];

        $nameIndex = array_search('الجهة الفرعية', $header, true);
        $codeIndex = array_search('رمز الجهة الفرعية', $header, true);

        $this->assertIsInt($nameIndex, 'the place name column disappeared');
        $this->assertIsInt($codeIndex, 'the place code column is missing');
        $this->assertSame($nameIndex + 1, $codeIndex, 'the code should sit beside the name');
        $this->assertSame('مدرسة الزهور', $rows[1][$nameIndex], 'the name was replaced rather than accompanied');
        $this->assertSame($this->place->public_code, $rows[1][$codeIndex]);
    }

    public function test_a_place_awaiting_backfill_exports_an_empty_code_cell(): void
    {
        $this->place->forceFill(['public_code' => null])->save();

        $rows = $this->rows($this->admin());
        $index = array_search('رمز الجهة الفرعية', $rows[0], true);

        $this->assertNull($rows[1][$index]);
    }

    public function test_the_code_column_goes_through_the_spreadsheet_safe_writer(): void
    {
        // Not because a generated code can start with `=` — it cannot — but
        // because the column must not be the one exception that bypasses the
        // writer if its source ever changes.
        $result = app(AccountExportService::class)->export($this->admin(), StarlinkAccount::query(), 'xlsx');
        $sheet = IOFactory::load($result['path'])->getActiveSheet();
        $header = $sheet->toArray()[0];
        $index = array_search('رمز الجهة الفرعية', $header, true);
        $cell = $sheet->getCell([(int) $index + 1, 2]);
        @unlink($result['path']);

        $this->assertNotSame(DataType::TYPE_FORMULA, $cell->getDataType());
        $this->assertSame(DataType::TYPE_INLINE, $cell->getDataType());
        $this->assertSame($this->place->public_code, $cell->getValueString());
    }

    public function test_the_restricted_supervisor_export_is_unchanged(): void
    {
        // Unchanged by the place code. It has grown since, by «حالة الخدمة» and
        // «الباقة», when the file was brought level with the supervisor's table
        // (`ExportColumnParityTest`) — and the code is still not among them.
        $header = $this->rows($this->supervisor())[0];

        $this->assertSame([
            'رقم الحساب', 'النوع', 'اسم الحساب', 'السيريال', 'رقم الطقم', 'معرّف UT', 'معرّف ACC',
            'التصنيف', 'الجهة', 'الجهة الفرعية', 'تاريخ الاستحقاق', 'تاريخ الدفع', 'نوع الملكية',
            'ملاحظات', 'حالة الخدمة', 'الباقة', 'تاريخ التفعيل', 'آخر تحديث',
        ], $header);
        $this->assertCount(18, $header);
        $this->assertNotContains('رمز الجهة الفرعية', $header);
    }

    public function test_no_place_code_reaches_a_restricted_export(): void
    {
        $result = app(AccountExportService::class)->export($this->supervisor(), StarlinkAccount::query(), 'csv');
        $body = (string) file_get_contents($result['path']);
        @unlink($result['path']);

        $this->assertStringContainsString('مدرسة الزهور', $body);
        $this->assertStringNotContainsString((string) $this->place->public_code, $body);
    }

    public function test_the_new_column_is_not_an_importable_field(): void
    {
        // It has no alias, in either language. The reader can never map a value
        // onto it, so nothing downstream can be driven by it — and a future
        // Smart Import that wants to use codes as a resolution hint has to add
        // the alias deliberately rather than inherit it.
        $reader = new ReflectionClass(AccountCsvReader::class);
        $aliases = $reader->getConstant('ALIASES');

        $this->assertNotContains('distribution_place_public_code', $aliases);
        // Under the current heading and the one it carried before the rename.
        $this->assertArrayNotHasKey('رمز الجهة الفرعية', $aliases);
        $this->assertArrayNotHasKey('رمز مكان التوزيع', $aliases);
        $this->assertArrayNotHasKey('distribution_place_public_code', $aliases);
    }

    public function test_the_new_header_changes_nothing_about_how_a_file_is_read(): void
    {
        // The basis of the export decision, asserted directly: a header row
        // with the code column and one without produce the same recognised
        // fields and the same values. An unknown header is skipped, not
        // counted, so no other column shifts.
        $without = $this->analyze(
            '"رقم الحساب","الجهة الفرعية","serial_number"',
            '"700","مدرسة الزهور","SN-1"',
        );
        $with = $this->analyze(
            '"رقم الحساب","الجهة الفرعية","رمز الجهة الفرعية","serial_number"',
            '"700","مدرسة الزهور","B29RHT","SN-1"',
        );

        $this->assertSame('700', $with['rows'][0]['account_number']);
        $this->assertSame('SN-1', $with['rows'][0]['serial_number'], 'a later column shifted');

        // The strongest form: the parsed row is byte-for-byte what it was
        // before the column existed, and the code is nowhere in it.
        $this->assertSame($without['rows'], $with['rows']);
        $this->assertSame($without['summary'], $with['summary']);
        $this->assertArrayNotHasKey('distribution_place_public_code', $with['rows'][0]);
        $this->assertTrue($without['had_header']);
        $this->assertTrue($with['had_header']);
    }

    /**
     * @return array<string,mixed>
     *
     * Written without a BOM on purpose. A BOM immediately before an opening
     * quote makes PHP's `fgetcsv` treat the first field as unquoted, so its
     * literal quotes survive and the first header cell stops matching any
     * alias. That is a pre-existing property of the reader and of the
     * BOM-prefixed CSV the exporter writes; it predates this phase, is
     * unrelated to the new column, and is deliberately not changed here.
     */
    private function analyze(string $header, string $row): array
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'pc-import-');
        file_put_contents($path, $header."\n".$row."\n");
        $analysis = app(AccountCsvReader::class)->analyze($path, 100);
        @unlink($path);

        return $analysis;
    }

    // -- helpers --------------------------------------------------------------

    /** @return array<int,array<int,mixed>> */
    private function rows(User $user): array
    {
        $result = app(AccountExportService::class)->export($user, StarlinkAccount::query(), 'xlsx');
        $rows = IOFactory::load($result['path'])->getActiveSheet()->toArray();
        @unlink($result['path']);

        return $rows;
    }

    private function admin(): User
    {
        $user = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_admin' => true]);
        app(PlatformPermissionService::class)->bootstrapGrant(
            $user, PlatformPermissionService::ACCOUNTS_EXPORT, new GrantExplicitPermissionCommand,
        );

        return $user->fresh();
    }

    private function supervisor(): User
    {
        $user = User::factory()->create(['role' => User::ROLE_CLASSIFICATION_SUPERVISOR]);
        (new UserScopeGrant)->forceFill([
            'user_id' => $user->id, 'classification_id' => $this->mine->id, 'granted_at' => now(),
        ])->save();

        return $user->fresh();
    }
}
