<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\Accounts\Services\AccountExportService;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Console\GrantExplicitPermissionCommand;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\Feature\Concerns\WithdrawsGlobalAccountVisibility;
use Tests\TestCase;

/**
 * An export is a data-egress channel, so it gets the same treatment as the API:
 * the caller's scope decides the rows, their permissions decide the columns.
 */
final class AccountExportTest extends TestCase
{
    use RefreshDatabase;
    use WithdrawsGlobalAccountVisibility;

    private Entity $entity;

    private DistributionPlace $place;

    private DistributionPlace $otherPlace;

    protected function setUp(): void
    {
        parent::setUp();

        $shams = Classification::create(['name' => 'شركة الشام']);
        $this->entity = new Entity;
        $this->entity->forceFill(['classification_id' => $shams->id, 'name' => 'المدير محمد'])->save();
        $this->place = new DistributionPlace;
        $this->place->forceFill(['entity_id' => $this->entity->id, 'name' => 'مدرسة الزهور'])->save();

        $furat = Classification::create(['name' => 'شركة الفرات']);
        $otherEntity = new Entity;
        $otherEntity->forceFill(['classification_id' => $furat->id, 'name' => 'مدير الفرات'])->save();
        $this->otherPlace = new DistributionPlace;
        $this->otherPlace->forceFill(['entity_id' => $otherEntity->id, 'name' => 'مركز الفرات'])->save();

        $this->account('500', $this->place, 'متأخر');
        $this->account('501', $this->place, 'مسدد');
        $this->account('900', $this->otherPlace, 'مسدد');
    }

    public function test_export_requires_the_explicit_permission(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_admin' => true]);

        $this->expectExceptionMessage('permission_denied');
        app(AccountExportService::class)->export($admin, StarlinkAccount::query(), 'xlsx');
    }

    public function test_export_contains_only_rows_inside_the_users_scope(): void
    {
        $user = $this->exporter(User::ROLE_EMPLOYEE);
        $this->grantScope($user, 'entity_id', $this->entity->id);

        $rows = $this->rowsOf($user, 'xlsx');
        $numbers = array_column(array_slice($rows, 1), 0);

        $this->assertEqualsCanonicalizing(['500', '501'], $numbers);
    }

    public function test_export_omits_sensitive_columns_without_permission(): void
    {
        $user = $this->exporter(User::ROLE_EMPLOYEE);
        $this->grantScope($user, 'entity_id', $this->entity->id);

        $header = $this->rowsOf($user, 'xlsx')[0];

        $this->assertNotContains('الحالة المالية', $header);
        $this->assertNotContains('حساب الفوترة', $header);
        $this->assertContains('رقم الحساب', $header);
    }

    public function test_a_full_readers_file_carries_the_activation_columns_its_table_shows(): void
    {
        // The owner's report, from the side it reproduced on: the unrestricted
        // file never had «تاريخ التفعيل» — nor «الباقة» or «المصدر» — while the
        // same person's table showed all three. Both formats, real values.
        StarlinkAccount::query()->where('account_number', '500')->firstOrFail()->forceFill([
            'activated_at' => '2026-09-14 08:30:00',
            'package' => '100gb',
            'origin' => 'manual',
        ])->save();
        $user = $this->exporter(User::ROLE_EMPLOYEE);
        $this->grantScope($user, 'entity_id', $this->entity->id);

        $xlsx = $this->rowsOf($user, 'xlsx');
        $result = app(AccountExportService::class)->export($user, StarlinkAccount::query(), 'csv');
        $lines = preg_split("/\r\n/", trim((string) file_get_contents($result['path']))) ?: [];
        @unlink($result['path']);
        $csv = array_map(fn (string $line): array => str_getcsv($line, ',', '"', '\\'), $lines);
        $csv[0][0] = ltrim((string) $csv[0][0], "\u{FEFF}");

        foreach (['xlsx' => $xlsx, 'csv' => $csv] as $format => $rows) {
            $header = $rows[0];
            $row = $rows[array_search('500', array_column($rows, 0), true)];
            $this->assertSame('2026-09-14 08:30:00', $row[array_search('تاريخ التفعيل', $header, true)], $format);
            $this->assertSame('100 GB', $row[array_search('الباقة', $header, true)], $format);
            $this->assertSame('manual', $row[array_search('المصدر', $header, true)], $format);
        }
    }

    public function test_the_full_file_keeps_its_columns_and_order(): void
    {
        // The intended full export, pinned whole: the columns it had, in the
        // order it had them, with the three the table showed and the file
        // lacked placed as the table places them — before «آخر تحديث» — and the
        // sensitive three still last, for a reader who holds their permission.
        $header = $this->rowsOf($this->exporter(User::ROLE_ADMIN), 'xlsx')[0];

        $this->assertSame([
            'رقم الحساب', 'اسم الحساب', 'النوع', 'نوع الجهاز', 'التصنيف', 'الجهة', 'الجهة الفرعية',
            'رمز الجهة الفرعية', 'السيريال', 'رقم الطقم', 'معرّف UT', 'معرّف ACC', 'الإتاحة', 'حالة الخدمة',
            'حالة التخصيص', 'نوع الملكية', 'تاريخ الاستحقاق', 'تاريخ الدفع', 'ملاحظات', 'نشط',
            'تاريخ التفعيل', 'الباقة', 'المصدر', 'آخر تحديث',
            'الحالة المالية', 'حساب الفوترة', 'رمز الأمين', 'القيمة المالية',
        ], $header);
    }

    public function test_a_reader_who_sees_the_price_gets_it_in_both_formats(): void
    {
        // The owner's ruling (2026-10-14): «القيمة المالية» reaches the file of
        // a reader whose table shows it. The table's key names no column, so
        // the assertion is on the stored amount itself — a cell read through
        // the key would be empty on every row and still pass a header check.
        StarlinkAccount::query()->where('account_number', '500')->firstOrFail()
            ->forceFill(['financial_value_amount' => '130.00'])->save();
        $user = $this->exporter(User::ROLE_EMPLOYEE);
        $this->grantScope($user, 'entity_id', $this->entity->id);
        $this->grantSensitive($user);

        foreach (['xlsx', 'csv'] as $format) {
            $rows = $this->rowsIn($user, $format);
            $column = array_search('القيمة المالية', $rows[0], true);
            $this->assertIsInt($column, "{$format}: the price is missing for a reader who sees it");
            $byNumber = array_column($rows, $column, 0);
            $this->assertSame('130.00', $byNumber['500'], $format);
            // An account with no price is an empty cell, as the table's dash.
            $this->assertContains($byNumber['501'], [null, ''], $format);
        }
    }

    public function test_a_reader_who_does_not_see_the_price_never_gets_it(): void
    {
        StarlinkAccount::query()->where('account_number', '500')->firstOrFail()
            ->forceFill(['financial_value_amount' => '98765.43'])->save();
        $user = $this->exporter(User::ROLE_EMPLOYEE);
        $this->grantScope($user, 'entity_id', $this->entity->id);

        foreach (['xlsx', 'csv'] as $format) {
            $rows = $this->rowsIn($user, $format);
            $this->assertNotContains('القيمة المالية', $rows[0], $format);
            $this->assertStringNotContainsString('98765', implode("\n", array_map('strval', array_merge(...$rows))), $format);
            // The control: the row is in the file, so the absence is the gate.
            $this->assertContains('500', array_column($rows, 0), $format);
        }
    }

    public function test_billing_cannot_export_even_with_the_explicit_permission_and_a_scope(): void
    {
        // Export used to hand Billing the financial columns for its scoped
        // rows. The account domain is closed to the role now, so neither the
        // explicit export grant nor a scope grant opens the file.
        $user = $this->exporter(User::ROLE_BILLING);
        $this->grantScope($user, 'entity_id', $this->entity->id);

        $this->expectExceptionMessage('permission_denied');
        app(AccountExportService::class)->export($user, StarlinkAccount::query(), 'xlsx');
    }

    public function test_account_number_is_written_as_text(): void
    {
        $user = $this->exporter(User::ROLE_ADMIN);

        $result = app(AccountExportService::class)->export($user, StarlinkAccount::query(), 'xlsx');
        $sheet = IOFactory::load($result['path'])->getActiveSheet();

        // A numeric-looking account number must survive as a string, or a
        // round-trip through Excel silently reformats it. Text is written as
        // an inline string, which PhpSpreadsheet reads back as type inlineStr.
        $cell = $sheet->getCell('A2');
        $this->assertSame(DataType::TYPE_INLINE, $cell->getDataType());
        $this->assertSame('500', $cell->getValueString());
        @unlink($result['path']);
    }

    public function test_csv_format_is_supported(): void
    {
        $user = $this->exporter(User::ROLE_ADMIN);

        $result = app(AccountExportService::class)->export($user, StarlinkAccount::query(), 'csv');

        $this->assertStringEndsWith('.csv', $result['filename']);
        $this->assertSame(3, $result['rows']);
        $this->assertStringContainsString('رقم الحساب', file_get_contents($result['path']));
        @unlink($result['path']);
    }

    public function test_export_is_refused_when_it_exceeds_the_row_cap(): void
    {
        // The cap is per format now: CSV streams a row at a time and XLSX builds
        // the whole sheet in memory, so a single shared number could only ever be
        // wrong for one of them.
        config()->set('accounts.export.xlsx_max_rows', 1);
        $user = $this->exporter(User::ROLE_ADMIN);

        $this->expectExceptionMessage('export_too_large');
        app(AccountExportService::class)->export($user, StarlinkAccount::query(), 'xlsx');
    }

    public function test_export_writes_an_audit_event(): void
    {
        $user = $this->exporter(User::ROLE_ADMIN);

        $result = app(AccountExportService::class)->export($user, StarlinkAccount::query(), 'xlsx');
        @unlink($result['path']);

        $this->assertDatabaseHas('audit_events', [
            'action' => 'accounts.export.performed',
            'result' => 'success',
        ]);
    }

    /** @return list<list<mixed>> */
    private function rowsOf(User $user, string $format): array
    {
        $result = app(AccountExportService::class)->export($user, StarlinkAccount::query(), $format);
        $rows = IOFactory::load($result['path'])->getActiveSheet()->toArray();
        @unlink($result['path']);

        return $rows;
    }

    /** @return list<list<mixed>> */
    private function rowsIn(User $user, string $format): array
    {
        if ($format === 'xlsx') {
            return $this->rowsOf($user, 'xlsx');
        }

        $result = app(AccountExportService::class)->export($user, StarlinkAccount::query(), 'csv');
        $lines = preg_split("/\r\n/", trim((string) file_get_contents($result['path']))) ?: [];
        @unlink($result['path']);
        $rows = array_map(fn (string $line): array => str_getcsv($line, ',', '"', '\\'), $lines);
        $rows[0][0] = ltrim((string) $rows[0][0], "\u{FEFF}");

        return $rows;
    }

    private function grantSensitive(User $user): void
    {
        DB::table('platform_user_permissions')->insert([
            'user_id' => $user->id,
            'permission_id' => DB::table('platform_permissions')
                ->where('key', PlatformPermissionService::ACCOUNTS_SENSITIVE_VIEW)->value('id'),
            'effect' => 'allow',
            'granted_by_user_id' => $user->id, 'granted_at' => now(),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function exporter(string $role): User
    {
        $user = User::factory()->create(['role' => $role, 'is_admin' => $role === User::ROLE_ADMIN]);
        app(PlatformPermissionService::class)->bootstrapGrant(
            $user,
            PlatformPermissionService::ACCOUNTS_EXPORT,
            new GrantExplicitPermissionCommand,
        );

        return $user->fresh();
    }

    private function account(string $number, DistributionPlace $place, string $financial): void
    {
        $account = StarlinkAccount::createWithNumber(['account_number' => $number]);
        $account->forceFill([
            'device_type' => 'standard',
            'classification_id' => $place->entity->classification_id,
            'entity_id' => $place->entity_id,
            'distribution_place_id' => $place->id,
            'financial_status' => $financial,
            'billing_account' => 'BILL-'.$number,
        ])->save();
    }

    private function grantScope(User $user, string $column, int $id): void
    {
        $this->withdrawGlobalAccountVisibility($user);

        $grant = new UserScopeGrant;
        $grant->forceFill(['user_id' => $user->id, $column => $id, 'granted_at' => now()])->save();
    }
}
