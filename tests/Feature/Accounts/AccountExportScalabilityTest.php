<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\AccountExportService;
use App\Modules\Accounts\Services\ExportTooLarge;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Console\GrantExplicitPermissionCommand;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\IReadFilter;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/**
 * Export cost, and the guard that keeps it inside a request.
 *
 * Two production defects live here, both found by measuring rather than reading.
 *
 * The export declared eager loads and then iterated with `cursor()`, which
 * silently discards them — so every row re-queried its classification, entity and
 * place. Measured at 11,000 rows: 33,012 queries, exactly three per row, against
 * 100 after the fix. The `with()` call above the loop is what made it invisible;
 * the code read as though the problem were already solved.
 *
 * And PhpSpreadsheet builds the whole sheet in memory before writing, so peak
 * memory scales with row count and the process *dies* rather than degrading. At a
 * 128M limit the real ceiling is ~5,000 rows for CSV and ~4,000 for XLSX, while
 * the configured cap was 50,000 — so the `export_too_large` guard never fired and
 * an operator with a real estate got a fatal OOM instead of a clean refusal.
 *
 * Both formats stream now — CSV first, then XLSX once the estate (about 5,000
 * accounts) outgrew the 2,000-row XLSX cap — so the tests below hold both to
 * the same two properties: queries per chunk, and memory that does not grow
 * with the rows.
 */
final class AccountExportScalabilityTest extends TestCase
{
    use RefreshDatabase;

    private Classification $classification;

    private Entity $entity;

    private DistributionPlace $place;

    protected function setUp(): void
    {
        parent::setUp();

        $this->classification = Classification::create(['name' => 'شركة الشام']);
        $this->entity = new Entity;
        $this->entity->forceFill([
            'classification_id' => $this->classification->id, 'name' => 'المدير محمد',
        ])->save();
        $this->place = new DistributionPlace;
        $this->place->forceFill(['entity_id' => $this->entity->id, 'name' => 'مدرسة الزهور'])->save();
    }

    /** @return array<string,array{string}> */
    public static function formats(): array
    {
        return ['csv' => ['csv'], 'xlsx' => ['xlsx']];
    }

    #[DataProvider('formats')]
    public function test_export_query_count_does_not_scale_with_row_count(string $format): void
    {
        // The deterministic N+1 guard. Hierarchy is eager-loaded per chunk, so
        // tripling the rows inside one chunk must not triple the queries.
        $actor = $this->exporter();

        $small = $this->countQueries($actor, 20, $format);
        $large = $this->countQueries($actor, 200, $format);

        $this->assertLessThan(
            $small * 2,
            $large,
            "200 rows cost {$large} queries against {$small} for 20 — eager loading is being discarded again",
        );
    }

    #[DataProvider('formats')]
    public function test_hierarchy_is_not_queried_once_per_row(string $format): void
    {
        // The narrowest form: count only the hierarchy SELECTs. With 60 rows in
        // one chunk this is a handful; with cursor() it was 180.
        $actor = $this->exporter();
        $this->seedAccounts(60);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $result = app(AccountExportService::class)->export($actor, StarlinkAccount::query(), $format);
        @unlink($result['path']);
        $log = DB::getQueryLog();
        DB::disableQueryLog();

        $hierarchy = 0;
        foreach ($log as $entry) {
            $sql = strtolower((string) $entry['query']);
            if (str_contains($sql, 'from "classifications"')
                || str_contains($sql, 'from "entities"')
                || str_contains($sql, 'from "distribution_places"')) {
                $hierarchy++;
            }
        }

        $this->assertLessThanOrEqual(
            9,
            $hierarchy,
            "60 rows cost {$hierarchy} hierarchy queries — cursor() is discarding the eager loads",
        );
    }

    public function test_an_export_past_the_cap_is_refused_cleanly(): void
    {
        // The guard has to fire *before* the work starts. Its whole purpose is to
        // turn an out-of-memory fatal into a refusal the caller can act on, and a
        // cap set above what the process survives is not a guard at all.
        config()->set('accounts.export.csv_max_rows', 5);
        $actor = $this->exporter();
        $this->seedAccounts(6);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('export_too_large');
        app(AccountExportService::class)->export($actor, StarlinkAccount::query(), 'csv');
    }

    public function test_each_default_cap_stays_within_what_its_format_survives(): void
    {
        // Pins the measurements to the config, per format.
        //
        // XLSX used to build the whole sheet in memory and die rather than
        // degrade — fatal by 6,000 rows at a 128M limit — so its cap was held at
        // or below 5,000 and sat at 2,000. It streams now, flat at +4.6 MB from
        // 2,000 to 20,000 rows, and its ceiling is delivery time like CSV's: it
        // must cover the owner's estate of about 5,000 accounts, and it may not
        // pass 10,000, the most rows measured within a few seconds and the CSV
        // cap it must stay under.
        //
        // Streamed CSV holds one chunk regardless of size: 28MB flat from 2,000
        // to 20,000 rows. Its ceiling is delivery time — 7.3s at 10,000, 14.1s at
        // 20,000 — so it is capped above XLSX and still below the ten-second
        // line.
        //
        // Raising either should mean changing this test and reading why. The
        // numbers are in config/accounts.php; the harness that produced them is
        // tests/Benchmark/AccountExportBenchmarkTest.php.
        $this->assertGreaterThanOrEqual(
            5000,
            (int) config('accounts.export.xlsx_max_rows'),
            'the XLSX cap no longer covers the estate',
        );
        $this->assertLessThanOrEqual(
            10000,
            (int) config('accounts.export.xlsx_max_rows'),
            'the XLSX cap is above the largest row count measured for it',
        );

        $this->assertLessThanOrEqual(
            20000,
            (int) config('accounts.export.csv_max_rows'),
            'the CSV cap is above the largest measured row count',
        );

        $this->assertGreaterThan(
            (int) config('accounts.export.xlsx_max_rows'),
            (int) config('accounts.export.csv_max_rows'),
            'CSV is meant to be the format for a large export; its cap must exceed XLSX',
        );
    }

    public function test_an_export_within_the_cap_still_produces_every_row(): void
    {
        // The fix must not have changed what comes out. Chunking iterates in the
        // same account_number order and writes the same rows.
        $actor = $this->exporter();
        $this->seedAccounts(25);

        $result = app(AccountExportService::class)->export($actor, StarlinkAccount::query(), 'csv');
        $contents = file_get_contents($result['path']);

        $lines = array_values(array_filter(explode("\n", (string) $contents), static fn ($l) => trim($l) !== ''));
        $this->assertCount(26, $lines, 'header plus 25 rows');

        // Order is preserved across chunk boundaries.
        $this->assertStringContainsString('700000', $lines[1]);
        $this->assertStringContainsString('700024', $lines[25]);
    }

    public function test_the_estate_exports_as_xlsx_with_every_row_in_order(): void
    {
        // The owner's case: about 5,000 accounts, as XLSX, which the 2,000-row
        // cap used to refuse. Every account once, in account-number order —
        // seeded upper half first, so insertion order cannot pass for it.
        $this->bulkSeed(2500, 2500);
        $this->bulkSeed(2500);

        $result = app(AccountExportService::class)->export($this->exporter(), StarlinkAccount::query(), 'xlsx');
        $numbers = $this->firstColumnOf($result['path']);
        @unlink($result['path']);

        $this->assertSame(5000, $result['rows']);
        $this->assertSame('رقم الحساب', array_shift($numbers));
        $expected = array_map(static fn (int $i): string => (string) (800000 + $i), range(0, 4999));
        $this->assertSame($expected, $numbers);
    }

    public function test_xlsx_memory_does_not_grow_with_the_rows(): void
    {
        // What made the old path unsafe, measured directly: PhpSpreadsheet took
        // about 40 MB more for 5,000 rows than for 1,000. Streamed, the two
        // cost the same — one chunk of models and one row of XML — and the
        // measured difference is under a megabyte either way.
        $actor = $this->exporter();
        $this->bulkSeed(1000);
        $small = $this->exportPeak($actor);

        $this->bulkSeed(4000, 1000);
        $large = $this->exportPeak($actor);

        $this->assertLessThan(
            4 * 1048576,
            $large - $small,
            sprintf('5,000 rows took %.1f MB more than 1,000 — the XLSX is being held in memory again', ($large - $small) / 1048576),
        );
    }

    public function test_one_row_past_the_default_xlsx_cap_is_refused_before_any_work(): void
    {
        // The real cap, not a lowered one: the guard has to hold at the number
        // production uses, with nothing written for the refused export.
        $cap = (int) config('accounts.export.xlsx_max_rows');
        $this->bulkSeed($cap + 1);
        $before = $this->exportFiles();

        try {
            app(AccountExportService::class)->export($this->exporter(), StarlinkAccount::query(), 'xlsx');
            $this->fail('an XLSX export past its cap was produced');
        } catch (ExportTooLarge $e) {
            $this->assertSame([$cap + 1, $cap, 'xlsx'], [$e->rows, $e->limit, $e->format]);
        }
        $this->assertSame($before, $this->exportFiles(), 'a refused export left a file behind');
    }

    public function test_a_failed_xlsx_export_leaves_no_file_behind(): void
    {
        // A failure halfway — here the second chunk — must not leave the output
        // or the writer's working files on disk, and must reach the caller.
        $this->bulkSeed(600);
        $seen = 0;
        StarlinkAccount::retrieved(function () use (&$seen): void {
            if (++$seen === 550) {
                throw new RuntimeException('failed mid-export');
            }
        });
        $actor = $this->exporter();
        $before = $this->exportFiles();

        try {
            app(AccountExportService::class)->export($actor, StarlinkAccount::query(), 'xlsx');
            $this->fail('the failure was swallowed');
        } catch (RuntimeException $e) {
            $this->assertSame('failed mid-export', $e->getMessage());
        } finally {
            StarlinkAccount::flushEventListeners();
        }

        $this->assertSame(550, $seen, 'the failure did not happen inside the export');
        $this->assertSame($before, $this->exportFiles(), 'a failed export left a file behind');
    }

    // -- helpers ---------------------------------------------------------------

    private function countQueries(User $actor, int $rows, string $format): int
    {
        StarlinkAccount::query()->forceDelete();
        $this->seedAccounts($rows);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $result = app(AccountExportService::class)->export($actor, StarlinkAccount::query(), $format);
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();
        @unlink($result['path']);

        return $count;
    }

    /** Peak bytes the export itself allocated, above what was in use before it. */
    private function exportPeak(User $actor): int
    {
        gc_collect_cycles();
        memory_reset_peak_usage();
        $before = memory_get_usage();
        $result = app(AccountExportService::class)->export($actor, StarlinkAccount::query(), 'xlsx');
        $peak = memory_get_peak_usage() - $before;
        @unlink($result['path']);

        return $peak;
    }

    /**
     * Seeds accounts in bulk, linked to the hierarchy. Insert rather than
     * Eloquent, so thousands of rows cost a fraction of a second; nothing the
     * export reads is set by a model event.
     */
    private function bulkSeed(int $count, int $offset = 0): void
    {
        $now = now();
        foreach (array_chunk(range($offset, $offset + $count - 1), 500) as $numbers) {
            DB::table('starlink_accounts')->insert(array_map(fn (int $i): array => [
                'account_number' => (string) (800000 + $i),
                'account_name' => "حساب {$i}",
                'classification_id' => $this->classification->id,
                'entity_id' => $this->entity->id,
                'distribution_place_id' => $this->place->id,
                'device_type' => 'standard',
                'serial_number' => sprintf('2DWC%011d', $i),
                'service_status' => $i % 2 === 0 ? 'فعال' : 'إيقاف مؤقت',
                'activated_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ], $numbers));
        }
    }

    /**
     * Column A of a workbook, read without loading the rest of it.
     *
     * @return list<string>
     */
    private function firstColumnOf(string $path): array
    {
        $reader = IOFactory::createReader('Xlsx');
        $reader->setReadDataOnly(true);
        $reader->setReadFilter(new class implements IReadFilter
        {
            public function readCell(string $columnAddress, int $row, string $worksheetName = ''): bool
            {
                return $columnAddress === 'A';
            }
        });
        $rows = $reader->load($path)->getActiveSheet()->toArray(null, false, false, false);

        return array_map(static fn (array $row): string => (string) $row[0], $rows);
    }

    /** @return list<string> every export output and working file in the temp directory */
    private function exportFiles(): array
    {
        $files = array_merge(
            glob(sys_get_temp_dir().'/acc-export-*') ?: [],
            glob(sys_get_temp_dir().'/acc-xlsx-*') ?: [],
        );
        sort($files);

        return $files;
    }

    private function seedAccounts(int $count): void
    {
        for ($i = 0; $i < $count; $i++) {
            $account = StarlinkAccount::createWithNumber(['account_number' => (string) (700000 + $i)]);
            $account->forceFill([
                'classification_id' => $this->classification->id,
                'entity_id' => $this->entity->id,
                'distribution_place_id' => $this->place->id,
                'device_type' => 'standard',
            ])->save();
        }
    }

    private function exporter(): User
    {
        $user = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_admin' => true]);
        app(PlatformPermissionService::class)->bootstrapGrant(
            $user, PlatformPermissionService::ACCOUNTS_EXPORT, new GrantExplicitPermissionCommand,
        );

        return $user->fresh();
    }
}
