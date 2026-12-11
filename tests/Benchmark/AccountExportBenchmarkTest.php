<?php

declare(strict_types=1);

namespace Tests\Benchmark;

use App\Models\User;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\AccountExportService;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Console\GrantExplicitPermissionCommand;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Measures the account export at production-like sizes. NOT part of any suite.
 *
 * The export caps in `accounts.export` are measured ceilings, and this is the
 * harness that measures them. It lives outside `tests/Feature` so the default
 * suite never seeds ten thousand accounts, and it is run one size per process,
 * because peak memory is a property of the process and a fatal at one size must
 * not hide the next:
 *
 *     EXPORT_BENCH_ROWS=5000 EXPORT_BENCH_FORMAT=xlsx \
 *         php -d memory_limit=128M vendor/bin/phpunit tests/Benchmark/AccountExportBenchmarkTest.php
 *
 * 128M is the PHP default the existing caps were measured against. It runs on
 * the test database (SQLite in memory), so its times compare formats and sizes
 * on one machine rather than predict production's. The estate
 * is shaped like the real one: every hierarchy level linked across a few hundred
 * places, every column filled, the owner's coloured statuses spread over the
 * rows, and the widest column set there is — an unrestricted reader holding the
 * sensitive-field permission.
 */
final class AccountExportBenchmarkTest extends TestCase
{
    use RefreshDatabase;

    private const STATUSES = ['فعال', 'إيقاف مؤقت', 'محظور', 'غير مفعل بعد', 'مفعل من قبل الجهة', 'جاهز للتفعيل'];

    public function test_measure_one_export(): void
    {
        $rows = (int) (getenv('EXPORT_BENCH_ROWS') ?: 2000);
        $format = (string) (getenv('EXPORT_BENCH_FORMAT') ?: 'xlsx');
        config()->set('accounts.export.csv_max_rows', $rows);
        config()->set('accounts.export.xlsx_max_rows', $rows);

        $places = $this->seedHierarchy();
        $this->seedAccounts($rows, $places);
        $actor = $this->exporter();

        $queries = 0;
        DB::listen(function () use (&$queries): void {
            $queries++;
        });

        gc_collect_cycles();
        memory_reset_peak_usage();
        // Bytes actually in use, not the allocator's pool: the pool never
        // shrinks after seeding, so it would hide what the export itself needs.
        $before = memory_get_usage();
        $started = hrtime(true);

        $result = app(AccountExportService::class)->export($actor, StarlinkAccount::query(), $format);

        $seconds = (hrtime(true) - $started) / 1e9;
        $peak = memory_get_peak_usage();
        $peakReal = memory_get_peak_usage(true);
        $bytes = (int) filesize($result['path']);
        @unlink($result['path']);

        fwrite(STDERR, sprintf(
            "\nEXPORT-BENCH format=%s rows=%d time=%.2fs export-peak=+%.1fMB (in use before %.1fMB, process peak %.1fMB) queries=%d file=%.0fKB limit=%s\n",
            $format, $result['rows'], $seconds, ($peak - $before) / 1048576, $before / 1048576, $peakReal / 1048576,
            $queries, $bytes / 1024, ini_get('memory_limit'),
        ));

        $this->assertSame($rows, $result['rows']);
    }

    /** @return list<array{int,int,int}> classification, entity, place ids */
    private function seedHierarchy(): array
    {
        $now = now();
        $places = [];
        for ($c = 1; $c <= 20; $c++) {
            $classificationId = (int) DB::table('classifications')->insertGetId([
                'name' => "تصنيف تجريبي {$c}", 'name_normalized' => "تصنيف تجريبي {$c}",
                'created_at' => $now, 'updated_at' => $now,
            ]);
            for ($e = 1; $e <= 5; $e++) {
                $entityId = (int) DB::table('entities')->insertGetId([
                    'classification_id' => $classificationId,
                    'name' => "جهة {$c}-{$e}", 'name_normalized' => "جهة {$c}-{$e}",
                    'created_at' => $now, 'updated_at' => $now,
                ]);
                for ($p = 1; $p <= 4; $p++) {
                    $placeId = (int) DB::table('distribution_places')->insertGetId([
                        'entity_id' => $entityId,
                        'name' => "مدرسة {$c}-{$e}-{$p}", 'name_normalized' => "مدرسة {$c}-{$e}-{$p}",
                        'public_code' => sprintf('P%05d', count($places) + 1),
                        'created_at' => $now, 'updated_at' => $now,
                    ]);
                    $places[] = [$classificationId, $entityId, $placeId];
                }
            }
        }

        return $places;
    }

    /** @param  list<array{int,int,int}>  $places */
    private function seedAccounts(int $count, array $places): void
    {
        $now = now();
        $batch = [];
        for ($i = 0; $i < $count; $i++) {
            [$classificationId, $entityId, $placeId] = $places[$i % count($places)];
            $batch[] = [
                'account_number' => (string) (100000 + $i),
                'account_name' => "حساب الشركة رقم {$i} — فرع المدينة",
                'type' => 'ستارلينك',
                'device_type' => $i % 3 === 0 ? 'mini' : 'standard',
                'classification_id' => $classificationId,
                'entity_id' => $entityId,
                'distribution_place_id' => $placeId,
                'serial_number' => sprintf('2DWC%011d', $i),
                'kit_number' => sprintf('KIT%09d', $i),
                'ut_number' => sprintf('ut%08x-%04x-%04x-%04x-%012x', $i, $i, $i, $i, $i),
                'acc_number' => sprintf('ACC-%07d-%05d-%02d', $i, $i % 99999, $i % 99),
                'service_status' => self::STATUSES[$i % count(self::STATUSES)],
                'ownership_type' => $i % 2 === 0 ? 'ملك الشركة' : 'ملك الجهة',
                'payment_due_date' => $now->copy()->addDays($i % 28)->toDateString(),
                'payment_date' => (string) (1 + $i % 28),
                'notes' => $i % 3 === 0 ? "ملاحظة تشغيلية على الحساب {$i}: تم التواصل مع الجهة" : null,
                'financial_status' => 'مدفوع',
                'billing_account' => sprintf('bg.%d', $i % 70),
                'ameen_code' => sprintf('AM-%06d', $i),
                'activated_at' => $i % 10 < 7 ? $now->copy()->subDays($i % 400)->toDateTimeString() : null,
                'package' => $i % 2 === 0 ? 'unlimited' : '100gb',
                'origin' => 'levant_link_import',
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ];
            if (count($batch) === 500) {
                DB::table('starlink_accounts')->insert($batch);
                $batch = [];
            }
        }
        if ($batch !== []) {
            DB::table('starlink_accounts')->insert($batch);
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
