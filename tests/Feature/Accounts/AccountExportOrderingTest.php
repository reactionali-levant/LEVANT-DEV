<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\AccountExportService;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Console\GrantExplicitPermissionCommand;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;
use ZipArchive;

/**
 * The export orders standard accounts in natural numeric order, THEN mini
 * accounts, applied globally before chunking; and the XLSX carries a real Excel
 * Table over every exported row.
 */
final class AccountExportOrderingTest extends TestCase
{
    use RefreshDatabase;

    private int $classificationId;

    private int $entityId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->classificationId = Classification::create(['name' => 'الشمال'])->id;
        $entity = new Entity;
        $entity->forceFill(['name' => 'فرع', 'classification_id' => $this->classificationId])->save();
        $this->entityId = $entity->id;
    }

    private function exporter(): User
    {
        $user = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_admin' => true]);
        app(PlatformPermissionService::class)->bootstrapGrant($user, PlatformPermissionService::ACCOUNTS_EXPORT, new GrantExplicitPermissionCommand);

        return $user->fresh();
    }

    private function account(string $number): StarlinkAccount
    {
        $a = StarlinkAccount::createWithNumber(['account_number' => $number, 'device_type' => str_starts_with($number, 'M') ? 'mini' : 'standard']);
        $a->forceFill(['classification_id' => $this->classificationId, 'entity_id' => $this->entityId])->saveQuietly();

        return $a;
    }

    private function bulk(string $prefix, int $from, int $to): void
    {
        $now = now();
        foreach (array_chunk(range($from, $to), 500) as $chunk) {
            DB::table('starlink_accounts')->insert(array_map(fn (int $i): array => [
                'account_number' => $prefix.$i,
                'classification_id' => $this->classificationId, 'entity_id' => $this->entityId,
                'device_type' => $prefix === 'M' ? 'mini' : 'standard',
                'created_at' => $now, 'updated_at' => $now,
            ], $chunk));
        }
    }

    private function columnA(string $path): array
    {
        $reader = IOFactory::createReader('Xlsx');
        $reader->setReadDataOnly(true);
        $rows = $reader->load($path)->getActiveSheet()->toArray(null, false, false, false);

        return array_map(static fn (array $r): string => (string) $r[0], $rows);
    }

    public function test_standard_then_mini_natural_order_applied_globally_across_chunks(): void
    {
        foreach (['1', '2', '10', '100'] as $n) {
            $this->account($n);
        }
        foreach (['M1', 'M2', 'M10'] as $n) {
            $this->account($n);
        }
        // Push well past one 500-row chunk so a per-chunk sort would betray itself.
        $this->bulk('', 2000, 2299);
        $this->bulk('M', 2000, 2299);

        $result = app(AccountExportService::class)->export($this->exporter(), StarlinkAccount::query(), 'xlsx');
        $column = $this->columnA($result['path']);
        @unlink($result['path']);

        $this->assertSame('رقم الحساب', array_shift($column));
        $this->assertSame(607, count($column));
        // Standard block (natural numeric) comes entirely before the mini block.
        $firstMini = null;
        $lastStd = null;
        foreach ($column as $i => $value) {
            if (str_starts_with($value, 'M')) {
                $firstMini ??= $i;
            } else {
                $lastStd = $i;
            }
        }
        $this->assertNotNull($firstMini);
        $this->assertLessThan($firstMini, $lastStd, 'a standard account appeared after a mini — ordering was not global');
        // 2 before 10 before 100 — natural numeric, not lexical.
        $this->assertSame(['1', '2', '10', '100'], array_slice($column, 0, 4));
        $this->assertSame('M1', $column[$firstMini]);
    }

    public function test_the_exported_xlsx_carries_a_real_table_over_all_rows(): void
    {
        $this->account('1');
        $this->account('2');
        $result = app(AccountExportService::class)->export($this->exporter(), StarlinkAccount::query(), 'xlsx');

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($result['path']) === true);
        $hasTable = $zip->locateName('xl/tables/table1.xml') !== false;
        $table = (string) $zip->getFromName('xl/tables/table1.xml');
        $zip->close();
        @unlink($result['path']);

        $this->assertTrue($hasTable, 'the export has no real Excel table');
        // Header + two data rows → ends at row 3; the filter covers the whole table.
        $this->assertMatchesRegularExpression('/\bref="A1:[A-Z]+3"/', $table);
        $this->assertStringContainsString('<autoFilter ref="A1:', $table);
    }
}
