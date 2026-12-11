<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Models\User;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\AccountCapabilities;
use App\Modules\Accounts\Services\AccountExportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The export carries the columns its reader's table shows — every difference
 * between the two is declared, never accidental.
 *
 * Two drifts reached production. The full file never had «تاريخ التفعيل» or
 * «الباقة», though every unrestricted reader's table showed both. And when the
 * owner gave the restricted projection «حالة الخدمة», «الباقة» and «تاريخ
 * التفعيل» (2026-09-20), the restricted file gained only the date. Both are the
 * same defect: two hand-kept lists, and nothing comparing them.
 *
 * The table's column set is `AccountCapabilities::columnOrder()`, the server's
 * own list the page draws from, so this compares the two server decisions
 * rather than a copy of either.
 */
final class ExportColumnParityTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string,array{string}> */
    public static function readers(): array
    {
        return [
            'classification supervisor (restricted)' => [User::ROLE_CLASSIFICATION_SUPERVISOR],
            'employee (full, no sensitive fields)' => [User::ROLE_EMPLOYEE],
            'admin (full, sensitive fields)' => [User::ROLE_ADMIN],
        ];
    }

    #[DataProvider('readers')]
    public function test_every_table_column_is_exported_or_deliberately_left_out(string $role): void
    {
        $user = $this->user($role);
        $file = array_keys(app(AccountExportService::class)->columnsFor($user));

        $missing = array_diff(
            app(AccountCapabilities::class)->columnOrder($user),
            $file,
            AccountExportService::NOT_EXPORTED,
        );

        $this->assertSame([], array_values($missing), "{$role} sees these on the table and not in the file");
    }

    #[DataProvider('readers')]
    public function test_every_exported_column_is_on_the_table_or_deliberately_file_only(string $role): void
    {
        $user = $this->user($role);
        $table = app(AccountCapabilities::class)->columnOrder($user);

        $extra = array_diff(
            array_keys(app(AccountExportService::class)->columnsFor($user)),
            $table,
            AccountExportService::EXPORT_ONLY,
        );

        $this->assertSame([], array_values($extra), "{$role}'s file carries these and the table does not");
    }

    public function test_a_scoped_file_is_exactly_its_table_in_the_tables_order(): void
    {
        // No exclusion applies to the restricted projection, and no file-only
        // column reaches it: the eighteen fields, in the order the page draws
        // them. `distribution_place_public_code` is among the file-only ones,
        // so this also keeps the place code out of a scoped file.
        foreach ([User::ROLE_CLASSIFICATION_SUPERVISOR, User::ROLE_SENDER] as $role) {
            $user = $this->user($role);

            $this->assertSame(
                app(AccountCapabilities::class)->columnOrder($user),
                array_keys(app(AccountExportService::class)->columnsFor($user)),
                "{$role}'s file and table disagree",
            );
        }
    }

    public function test_the_activation_date_is_in_every_readers_file(): void
    {
        // The owner's report, pinned per projection rather than inferred from
        // the general rule: it was missing from the full file.
        foreach (array_keys(self::readers()) as $label) {
            $role = self::readers()[$label][0];
            $columns = app(AccountExportService::class)->columnsFor($this->user($role));

            $this->assertSame('تاريخ التفعيل', $columns['activated_at'] ?? null, "{$label} has no activation date");
        }
    }

    public function test_the_declared_exceptions_are_not_stale(): void
    {
        // An exception that no longer describes a real difference would let a
        // future drift hide behind it, so each one must still be one.
        $readers = array_map(fn (array $row): User => $this->user($row[0]), array_values(self::readers()));
        $tables = array_merge(...array_map(fn (User $u): array => app(AccountCapabilities::class)->columnOrder($u), $readers));
        $files = array_merge(...array_map(fn (User $u): array => array_keys(app(AccountExportService::class)->columnsFor($u)), $readers));

        foreach (AccountExportService::NOT_EXPORTED as $column) {
            $this->assertContains($column, $tables, "NOT_EXPORTED names [{$column}], which no table shows");
            $this->assertNotContains($column, $files, "NOT_EXPORTED names [{$column}], which a file carries");
        }
        foreach (AccountExportService::EXPORT_ONLY as $column) {
            $this->assertContains($column, $files, "EXPORT_ONLY names [{$column}], which no file carries");
            $this->assertNotContains($column, $tables, "EXPORT_ONLY names [{$column}], which a table shows");
        }
    }

    public function test_a_sensitive_column_is_only_in_the_file_of_a_reader_who_may_see_it(): void
    {
        $service = app(AccountExportService::class);

        foreach ([User::ROLE_CLASSIFICATION_SUPERVISOR, User::ROLE_EMPLOYEE] as $role) {
            $columns = array_keys($service->columnsFor($this->user($role)));
            foreach (StarlinkAccount::SENSITIVE_FIELDS as $sensitive) {
                $this->assertNotContains($sensitive, $columns, "{$role}'s file carries [{$sensitive}]");
            }
        }

        // The control: the same columns DO reach a reader holding the key, so
        // the absence above is the permission working and not a blanket
        // refusal. All four, the price included since the owner's ruling of
        // 2026-10-14 — it was the one sensitive column left out.
        $admin = array_keys($service->columnsFor($this->user(User::ROLE_ADMIN)));
        $this->assertTrue(app(AccountCapabilities::class)->canViewSensitive($this->user(User::ROLE_ADMIN)));
        foreach (StarlinkAccount::SENSITIVE_FIELDS as $sensitive) {
            $this->assertContains($sensitive, $admin);
        }
        $this->assertNotContains('financial_value', AccountExportService::NOT_EXPORTED);
    }

    private function user(string $role): User
    {
        $user = User::query()->firstWhere('email', $role.'@parity.test')
            ?? User::factory()->create(['email' => $role.'@parity.test']);
        $user->forceFill(['role' => $role, 'is_admin' => $role === User::ROLE_ADMIN])->save();

        return $user->fresh();
    }
}
