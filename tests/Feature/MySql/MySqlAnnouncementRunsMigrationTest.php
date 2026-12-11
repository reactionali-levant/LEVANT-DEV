<?php

declare(strict_types=1);

namespace Tests\Feature\MySql;

use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

/**
 * The announcement-runs migration on the engine production runs it on.
 *
 * It moves a unique index from under a foreign key and adds a second foreign
 * key beside it; MySQL refuses to drop the last index a constraint still uses,
 * which SQLite never checks. So the upgrade from rows a production database
 * holds, the rollback, and the upgrade again are run here, each to the end.
 *
 * Skips rather than fails elsewhere, and the first test exists so a skipped run
 * can never be mistaken for a passing one.
 */
final class MySqlAnnouncementRunsMigrationTest extends TestCase
{
    private static bool $migrated = false;

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::getDriverName() !== 'mysql') {
            $this->markTestSkipped('Requires MySQL. Run with `composer test:mysql`.');
        }

        if (! self::$migrated) {
            $this->artisan('migrate:fresh', ['--force' => true])->run();
            self::$migrated = true;
        }
    }

    public function test_the_suite_is_actually_running_against_mysql(): void
    {
        $this->assertSame('mysql', DB::getDriverName());
        $this->assertTrue(Schema::hasTable('intake_announcement_runs'));
    }

    public function test_upgrade_from_old_rows_rollback_and_upgrade_again(): void
    {
        $migration = require base_path('app/Modules/StarlinkIntake/Database/migrations/2026_10_16_000001_create_intake_announcement_runs.php');
        DB::table('intake_announcement_deliveries')->delete();
        DB::table('intake_announcement_runs')->delete();
        DB::table('intake_announcements')->delete();

        $migration->down();
        $this->assertFalse(Schema::hasColumn('intake_announcement_deliveries', 'run_id'));

        $admin = User::factory()->create();
        $announcement = DB::table('intake_announcements')->insertGetId([
            'created_by_user_id' => $admin->id, 'text' => 'قديم', 'status' => 'sent', 'created_at' => now(), 'updated_at' => now(),
        ]);
        foreach ([['admin_user', $admin->id, '900'], ['sender', 1, '501'], ['sender', 2, '502']] as [$type, $id, $chat]) {
            DB::table('intake_announcement_deliveries')->insert([
                'announcement_id' => $announcement, 'recipient_type' => $type, 'recipient_id' => $id, 'telegram_id' => $chat,
                'status' => 'sent', 'attempted_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $migration->up();
        $this->assertSame(['test', 'send'], DB::table('intake_announcement_runs')->orderBy('id')->pluck('kind')->all());
        $this->assertSame(0, DB::table('intake_announcement_deliveries')->whereNull('run_id')->count());

        // No re-send yet, so the old shape comes back whole, and the upgrade runs again on it.
        $migration->down();
        $this->assertFalse(Schema::hasTable('intake_announcement_runs'));
        $this->assertSame(3, DB::table('intake_announcement_deliveries')->count());
        $migration->up();
        $runs = DB::table('intake_announcement_runs')->orderBy('id')->pluck('id')->all();
        $this->assertCount(2, $runs);

        // A re-send is a new run; within a run a recipient is still one delivery.
        $again = DB::table('intake_announcement_runs')->insertGetId([
            'announcement_id' => $announcement, 'kind' => 'send', 'text_snapshot' => 'مرة ثانية', 'status' => 'sending',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $row = ['announcement_id' => $announcement, 'run_id' => $again, 'recipient_type' => 'sender', 'recipient_id' => 1,
            'telegram_id' => '501', 'status' => 'pending', 'created_at' => now(), 'updated_at' => now()];
        DB::table('intake_announcement_deliveries')->insert($row);
        try {
            DB::table('intake_announcement_deliveries')->insert($row);
            $this->fail('one run delivered to one recipient twice');
        } catch (QueryException) {
            $this->assertSame(1, DB::table('intake_announcement_deliveries')->where('run_id', $again)->count());
        }

        // And once one exists, the rollback refuses rather than deleting it.
        try {
            $migration->down();
            $this->fail('the rollback dropped a re-send');
        } catch (RuntimeException $refused) {
            $this->assertStringContainsString('more than once', $refused->getMessage());
        }
        $this->assertTrue(Schema::hasTable('intake_announcement_runs'));
    }
}
