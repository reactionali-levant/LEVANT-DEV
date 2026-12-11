<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Models\User;
use App\Modules\Accounts\Enums\AllocationStatus;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\Accounts\Services\AccountCapabilities;
use App\Modules\Accounts\Services\AccountExportService;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Console\GrantExplicitPermissionCommand;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

/**
 * Export by role, without loosening the explicit key.
 *
 * `starlink-accounts.export` stays EXPLICIT_ONLY — it is the one that can hand
 * somebody a file they could not otherwise assemble. Its role-grantable
 * sibling, `starlink-accounts.export.scoped`, permits *invoking* the endpoint
 * and nothing else.
 *
 * The property this file exists to pin is that the permission decides whether a
 * file is produced and decides nothing about what is in it. Every assertion
 * below is really the same assertion from a different angle: the rows come from
 * AccountScopeResolver, the columns from AccountCapabilities, and neither key
 * moves either of them.
 */
final class ScopedAccountExportTest extends TestCase
{
    use RefreshDatabase;

    private Classification $mine;

    private Entity $myEntity;

    protected function setUp(): void
    {
        parent::setUp();

        $this->mine = Classification::create(['name' => 'شركة الشام']);
        $other = Classification::create(['name' => 'شركة الفرات']);
        $this->myEntity = $this->entity($this->mine, 'المدير محمد');
        $otherEntity = $this->entity($other, 'مدير الفرات');

        $this->account('M500', $this->place($this->myEntity, 'مدرسة الزهور'), AllocationStatus::Activated);
        $this->account('M501', $this->place($this->myEntity, 'مدرسة النور'), AllocationStatus::Available);
        $this->account('M900', $this->place($otherEntity, 'مركز الفرات'), AllocationStatus::Activated);
    }

    // ---- permission tiers ---------------------------------------------------

    public function test_the_explicit_export_permission_is_still_explicit_only(): void
    {
        $keys = app(PlatformPermissionService::class)->explicitPermissionKeys();

        $this->assertContains(PlatformPermissionService::ACCOUNTS_EXPORT, $keys);
        $this->assertNotContains(PlatformPermissionService::ACCOUNTS_EXPORT_SCOPED, $keys);
    }

    public function test_the_scoped_permission_is_role_grantable_and_cannot_be_issued_per_user(): void
    {
        // bootstrapGrant refuses anything that is not EXPLICIT_ONLY, which is
        // how the tier is enforced rather than merely declared.
        $this->expectExceptionMessage('permission_not_explicit');
        app(PlatformPermissionService::class)->bootstrapGrant(
            $this->user(User::ROLE_EMPLOYEE),
            PlatformPermissionService::ACCOUNTS_EXPORT_SCOPED,
            new GrantExplicitPermissionCommand,
        );
    }

    public function test_the_scoped_permission_reaches_exactly_the_two_approved_roles(): void
    {
        $permissions = app(PlatformPermissionService::class);

        foreach ([User::ROLE_EMPLOYEE, User::ROLE_CLASSIFICATION_SUPERVISOR] as $role) {
            $this->assertTrue(
                $permissions->allows($this->user($role, $role.'@scoped.test'), PlatformPermissionService::ACCOUNTS_EXPORT_SCOPED),
                "{$role} must hold scoped export by role",
            );
        }
        foreach ([User::ROLE_SENDER, User::ROLE_BILLING, User::ROLE_ADMIN] as $role) {
            $this->assertFalse(
                $permissions->allows($this->user($role, $role.'@scoped.test'), PlatformPermissionService::ACCOUNTS_EXPORT_SCOPED),
                "{$role} must not hold scoped export by role",
            );
        }
    }

    public function test_a_hand_issued_export_grant_still_does_not_reach_billing(): void
    {
        // The Phase 0c allow-list remains authoritative over both keys.
        $billing = $this->user(User::ROLE_BILLING);
        app(PlatformPermissionService::class)->bootstrapGrant(
            $billing, PlatformPermissionService::ACCOUNTS_EXPORT, new GrantExplicitPermissionCommand,
        );
        $permissions = app(PlatformPermissionService::class);

        $this->assertFalse($permissions->allows($billing->fresh(), PlatformPermissionService::ACCOUNTS_EXPORT));
        $this->assertFalse($permissions->allows($billing->fresh(), PlatformPermissionService::ACCOUNTS_EXPORT_SCOPED));
    }

    // ---- employee -------------------------------------------------------------

    public function test_an_employee_exports_without_any_per_user_grant(): void
    {
        $employee = $this->user(User::ROLE_EMPLOYEE);

        $rows = $this->exportRows($employee);

        // Global scope: every row, including the activation-ready one and the
        // other classification's.
        $this->assertSame(['M500', 'M501', 'M900'], array_column(array_slice($rows, 1), 0));
        $this->assertTrue(app(AccountCapabilities::class)->forUser($employee)['can_export']);
    }

    public function test_an_employee_export_still_omits_the_sensitive_columns(): void
    {
        // Scoped export permits invoking the endpoint. It does not confer
        // starlink-accounts.sensitive-fields.view, which employee never had.
        $header = $this->exportRows($this->user(User::ROLE_EMPLOYEE))[0];

        foreach (['الحالة المالية', 'حساب الفوترة', 'رمز الأمين'] as $sensitive) {
            $this->assertNotContains($sensitive, $header, "[{$sensitive}] must stay behind its own permission");
        }
    }

    public function test_the_employee_gained_no_administrative_permission_from_the_split(): void
    {
        $employee = $this->user(User::ROLE_EMPLOYEE);
        $permissions = app(PlatformPermissionService::class);

        foreach ([
            PlatformPermissionService::ACCOUNTS_EXPORT,
            PlatformPermissionService::ACCOUNTS_IMPORT,
            PlatformPermissionService::ACCOUNTS_SCOPE_GRANTS_MANAGE,
            PlatformPermissionService::PERMISSIONS_MANAGE,
            PlatformPermissionService::MASTER_DATA_CLASSIFICATIONS_MANAGE,
        ] as $denied) {
            $this->assertFalse($permissions->allows($employee, $denied), "employee must not hold {$denied}");
        }
    }

    // ---- classification supervisor --------------------------------------------

    public function test_a_supervisor_exports_its_branch_without_a_per_user_grant(): void
    {
        $rows = $this->exportRows($this->supervisor());

        $this->assertSame(['M500'], array_column(array_slice($rows, 1), 0));
    }

    public function test_a_supervisor_export_excludes_the_other_classification_and_the_available_pool(): void
    {
        $body = $this->exportBody($this->supervisor());

        $this->assertStringContainsString('M500', $body);
        $this->assertStringNotContainsString('M900', $body, 'another classification reached the file');
        $this->assertStringNotContainsString('M501', $body, 'activation-ready inventory reached the file');
        $this->assertStringNotContainsString('شركة الفرات', $body);
    }

    public function test_a_supervisor_export_carries_exactly_the_restricted_columns(): void
    {
        // Eighteen, not sixteen. The owner gave the restricted projection
        // «حالة الخدمة» and «الباقة» on the page and both Telegram cards
        // (2026-09-20) and the file never followed; it carries what the
        // supervisor's own table shows now, and still nothing else.
        $header = $this->exportRows($this->supervisor())[0];

        $this->assertSame([
            'رقم الحساب', 'النوع', 'اسم الحساب', 'السيريال', 'رقم الطقم', 'معرّف UT', 'معرّف ACC',
            'التصنيف', 'الجهة', 'الجهة الفرعية', 'تاريخ الاستحقاق', 'تاريخ الدفع', 'نوع الملكية',
            'ملاحظات', 'حالة الخدمة', 'الباقة', 'تاريخ التفعيل', 'آخر تحديث',
        ], $header);
    }

    public function test_a_supervisor_xlsx_carries_the_real_activation_date_of_its_own_rows_only(): void
    {
        $this->activate('M500', '2026-09-14 08:30:00', 'فعال', 'unlimited');
        $this->activate('M900', '2026-01-02 03:04:05', 'إيقاف مؤقت', '100gb');

        $result = app(AccountExportService::class)->export($this->supervisor(), StarlinkAccount::query(), 'xlsx');
        $sheet = IOFactory::load($result['path'])->getActiveSheet();
        @unlink($result['path']);
        $rows = $sheet->toArray();
        $column = array_search('تاريخ التفعيل', $rows[0], true);

        $this->assertIsInt($column, 'the activation date is missing from the supervisor\'s file');
        $this->assertSame(['M500'], array_column(array_slice($rows, 1), 0), 'another classification reached the file');
        $cell = $sheet->getCell([$column + 1, 2]);
        $this->assertSame('2026-09-14 08:30:00', $cell->getValueString());
        $this->assertSame(DataType::TYPE_INLINE, $cell->getDataType());
        $this->assertSame('فعال', $rows[1][array_search('حالة الخدمة', $rows[0], true)]);
        $this->assertSame('غير محدود', $rows[1][array_search('الباقة', $rows[0], true)]);

        $values = array_merge(...$rows);
        $this->assertNotContains('2026-01-02 03:04:05', $values, 'another classification\'s date reached the file');
        $this->assertNotContains('إيقاف مؤقت', $values);
    }

    public function test_a_supervisor_csv_carries_the_same_activation_date(): void
    {
        $this->activate('M500', '2026-09-14 08:30:00', 'فعال', 'unlimited');
        $this->activate('M900', '2026-01-02 03:04:05', 'إيقاف مؤقت', '100gb');

        $lines = preg_split("/\r\n/", trim($this->exportBody($this->supervisor()))) ?: [];
        $header = str_getcsv(ltrim($lines[0], "\u{FEFF}"), ',', '"', '\\');
        $row = str_getcsv($lines[1], ',', '"', '\\');

        $this->assertCount(2, $lines, 'exactly the header and the supervisor\'s one row');
        $this->assertSame('M500', $row[0]);
        $this->assertSame('2026-09-14 08:30:00', $row[array_search('تاريخ التفعيل', $header, true)]);
        $this->assertSame('فعال', $row[array_search('حالة الخدمة', $header, true)]);
        $this->assertSame('غير محدود', $row[array_search('الباقة', $header, true)]);
    }

    public function test_no_excluded_value_reaches_a_supervisor_export(): void
    {
        StarlinkAccount::query()->where('account_number', 'M500')->first()?->forceFill([
            'financial_status' => 'FINSECRET',
            'financial_value_amount' => 98765.43,
            'billing_account' => 'BILLSECRET',
            'ameen_code' => 'TEMPSECRET',
            'inventory_service_status' => 'INVSECRET',
            'origin' => 'ORIGINSECRET',
        ])->save();

        $supervisor = $this->supervisor();
        $csv = $this->exportBody($supervisor);
        // In both formats: the XLSX is a different writer, and a leak through
        // one would not show in the other.
        $xlsx = implode("\n", array_map('strval', array_merge(...$this->exportRows($supervisor))));

        foreach (['FINSECRET', '98765', 'BILLSECRET', 'TEMPSECRET', 'INVSECRET', 'ORIGINSECRET'] as $secret) {
            $this->assertStringNotContainsString($secret, $csv, "[{$secret}] reached a restricted CSV");
            $this->assertStringNotContainsString($secret, $xlsx, "[{$secret}] reached a restricted XLSX");
        }
        // The control: the row itself is in both, so the absence above is the
        // projection, not an empty file.
        $this->assertStringContainsString('M500', $csv);
        $this->assertStringContainsString('M500', $xlsx);
    }

    public function test_a_supervisor_holding_the_sensitive_key_still_gets_no_price(): void
    {
        // The price reaches a file only through the full projection. A
        // supervisor reads the restricted one whatever permission rows they
        // hold — their table never shows money — so even an explicit
        // sensitive-fields grant adds nothing to their file.
        StarlinkAccount::query()->where('account_number', 'M500')->firstOrFail()
            ->forceFill(['financial_value_amount' => '130.00', 'financial_status' => 'FINSECRET'])->save();
        $supervisor = $this->supervisor();
        DB::table('platform_user_permissions')->insert([
            'user_id' => $supervisor->id,
            'permission_id' => DB::table('platform_permissions')
                ->where('key', PlatformPermissionService::ACCOUNTS_SENSITIVE_VIEW)->value('id'),
            'effect' => 'allow',
            'granted_by_user_id' => $supervisor->id, 'granted_at' => now(),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->assertTrue(
            app(PlatformPermissionService::class)->allows($supervisor->fresh(), PlatformPermissionService::ACCOUNTS_SENSITIVE_VIEW),
            'the grant did not land, so the absence below would prove nothing',
        );

        $rows = $this->exportRows($supervisor->fresh());
        $csv = $this->exportBody($supervisor->fresh());

        $this->assertNotContains('القيمة المالية', $rows[0]);
        $this->assertStringNotContainsString('القيمة المالية', $csv);
        foreach (['130', 'FINSECRET'] as $secret) {
            $this->assertStringNotContainsString($secret, implode("\n", array_map('strval', array_merge(...$rows))));
            $this->assertStringNotContainsString($secret, $csv);
        }
        $this->assertSame(['M500'], array_column(array_slice($rows, 1), 0));
    }

    public function test_formula_safety_still_applies_to_a_scoped_export(): void
    {
        StarlinkAccount::query()->where('account_number', 'M500')->first()?->forceFill([
            'account_name' => '=HYPERLINK("http://attacker.test","invoice")',
        ])->save();

        $result = app(AccountExportService::class)->export($this->supervisor(), StarlinkAccount::query(), 'xlsx');
        $sheet = IOFactory::load($result['path'])->getActiveSheet();
        @unlink($result['path']);

        foreach ($sheet->getRowIterator(2) as $row) {
            foreach ($row->getCellIterator() as $cell) {
                $this->assertNotSame(DataType::TYPE_FORMULA, $cell->getDataType());
            }
        }
        $this->assertSame('=HYPERLINK("http://attacker.test","invoice")', $sheet->getCell('C2')->getValueString());
    }

    // ---- denied roles ----------------------------------------------------------

    public function test_a_sender_cannot_export(): void
    {
        $sender = $this->user(User::ROLE_SENDER);
        (new UserScopeGrant)->forceFill([
            'user_id' => $sender->id, 'entity_id' => $this->myEntity->id, 'granted_at' => now(),
        ])->save();

        $this->assertFalse(app(AccountCapabilities::class)->forUser($sender->fresh())['can_export']);
        $this->expectExceptionMessage('permission_denied');
        app(AccountExportService::class)->export($sender->fresh(), StarlinkAccount::query(), 'xlsx');
    }

    public function test_billing_cannot_export_even_with_a_scope_grant(): void
    {
        $billing = $this->user(User::ROLE_BILLING);
        (new UserScopeGrant)->forceFill([
            'user_id' => $billing->id, 'classification_id' => $this->mine->id, 'granted_at' => now(),
        ])->save();

        $this->assertFalse(app(AccountCapabilities::class)->forUser($billing->fresh())['can_export']);
        $this->expectExceptionMessage('permission_denied');
        app(AccountExportService::class)->export($billing->fresh(), StarlinkAccount::query(), 'xlsx');
    }

    public function test_a_denied_export_produces_no_account_or_hierarchy_information(): void
    {
        foreach ([User::ROLE_SENDER, User::ROLE_BILLING] as $role) {
            $user = $this->user($role, $role.'@denied.test');
            $message = null;
            try {
                app(AccountExportService::class)->export($user, StarlinkAccount::query(), 'xlsx');
            } catch (InvalidArgumentException $e) {
                $message = $e->getMessage();
            }

            $this->assertSame('permission_denied', $message, "{$role} must be refused");
            foreach (['M500', 'M900', 'شركة الشام', 'شركة الفرات', 'المدير محمد'] as $secret) {
                $this->assertStringNotContainsString($secret, (string) $message);
            }
        }
    }

    // ---- admin -----------------------------------------------------------------

    public function test_an_admin_keeps_its_existing_explicit_export_path(): void
    {
        // Unchanged by the split: an admin exports with the explicit key it
        // always needed, and receives its full projection including the
        // sensitive columns its role grants.
        $admin = $this->user(User::ROLE_ADMIN);
        app(PlatformPermissionService::class)->bootstrapGrant(
            $admin, PlatformPermissionService::ACCOUNTS_EXPORT, new GrantExplicitPermissionCommand,
        );

        $rows = $this->exportRows($admin->fresh());

        $this->assertSame(['M500', 'M501', 'M900'], array_column(array_slice($rows, 1), 0));
        $this->assertContains('الحالة المالية', $rows[0]);
    }

    public function test_an_admin_without_the_explicit_grant_is_still_refused(): void
    {
        // The split granted nothing to admin, so its behaviour is exactly what
        // it was before this change.
        $this->expectExceptionMessage('permission_denied');
        app(AccountExportService::class)->export($this->user(User::ROLE_ADMIN), StarlinkAccount::query(), 'xlsx');
    }

    // ---- fixtures ----------------------------------------------------------------

    private function activate(string $number, string $at, string $status, string $package): void
    {
        StarlinkAccount::query()->where('account_number', $number)->firstOrFail()->forceFill([
            'activated_at' => $at,
            'service_status' => $status,
            'package' => $package,
        ])->save();
    }

    private function supervisor(): User
    {
        $user = $this->user(User::ROLE_CLASSIFICATION_SUPERVISOR, 'supervisor@scoped.test');
        (new UserScopeGrant)->forceFill([
            'user_id' => $user->id, 'classification_id' => $this->mine->id, 'granted_at' => now(),
        ])->save();

        return $user->fresh();
    }

    /** @return array<int,array<int,mixed>> */
    private function exportRows(User $user): array
    {
        $result = app(AccountExportService::class)->export($user, StarlinkAccount::query(), 'xlsx');
        $rows = IOFactory::load($result['path'])->getActiveSheet()->toArray();
        @unlink($result['path']);

        return $rows;
    }

    private function exportBody(User $user): string
    {
        $result = app(AccountExportService::class)->export($user, StarlinkAccount::query(), 'csv');
        $body = (string) file_get_contents($result['path']);
        @unlink($result['path']);

        return $body;
    }

    private function user(string $role, ?string $email = null): User
    {
        $user = User::factory()->create(['email' => $email ?? $role.'@example.test']);
        $user->forceFill(['role' => $role, 'is_admin' => $role === User::ROLE_ADMIN])->save();

        return $user->fresh();
    }

    private function entity(Classification $classification, string $name): Entity
    {
        $entity = new Entity;
        $entity->forceFill(['classification_id' => $classification->id, 'name' => $name])->save();

        return $entity;
    }

    private function place(Entity $entity, string $name): DistributionPlace
    {
        $place = new DistributionPlace;
        $place->forceFill(['entity_id' => $entity->id, 'name' => $name])->save();

        return $place;
    }

    private function account(string $number, DistributionPlace $place, AllocationStatus $status): void
    {
        $account = StarlinkAccount::createWithNumber(['account_number' => $number]);
        $account->forceFill([
            'classification_id' => $place->entity->classification_id,
            'entity_id' => $place->entity_id,
            'distribution_place_id' => $place->id,
            'allocation_status' => $status,
            'activated_at' => $status === AllocationStatus::Activated ? now() : null,
        ])->save();
    }
}
