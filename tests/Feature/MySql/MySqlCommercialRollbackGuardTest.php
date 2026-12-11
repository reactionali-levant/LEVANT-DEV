<?php

declare(strict_types=1);

namespace Tests\Feature\MySql;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

/**
 * Rollbacks that would drop financial evidence, or narrow a CHECK under rows
 * that rely on it, refuse first (2026-10-31 review) — on the engine whose DDL
 * is not transactional, where a CHECK re-added half-way leaves a table with
 * none. Each guard is run with its evidence present (refused, nothing moved)
 * and without it (the rollback and the migration run again cleanly).
 *
 * Foreign keys are switched off for the raw rows: the guards are under test.
 */
final class MySqlCommercialRollbackGuardTest extends TestCase
{
    private const ACCOUNTS = 'app/Modules/Accounts/Database/migrations/';

    private const INTAKE = 'app/Modules/StarlinkIntake/Database/migrations/';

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
        DB::statement('SET FOREIGN_KEY_CHECKS=0');
    }

    protected function tearDown(): void
    {
        if (DB::getDriverName() === 'mysql') {
            foreach (['provider_billing_invoice_batch_items', 'intake_activation_jobs', 'intake_plan_change_executions'] as $table) {
                DB::table($table)->delete();
            }
            DB::table('starlink_accounts')->update(['commercial_plan_id' => null, 'commercial_plan_price_id' => null]);
            DB::statement('SET FOREIGN_KEY_CHECKS=1');
        }
        parent::tearDown();
    }

    public function test_the_suite_is_actually_running_against_mysql(): void
    {
        $this->assertSame('mysql', DB::getDriverName());
    }

    public function test_an_invoice_rows_price_version_is_never_dropped(): void
    {
        $this->invoiceItem(['commercial_plan_price_id' => 7]);
        $this->assertRefusedThenClean(self::ACCOUNTS.'2026_10_29_000001_add_commercial_price_snapshot_to_invoice_items.php',
            'provider_billing_invoice_batch_items', 'commercial_plan_price_id',
            fn () => DB::table('provider_billing_invoice_batch_items')->delete());
    }

    public function test_an_invoice_rows_free_bucket_is_never_dropped(): void
    {
        $this->invoiceItem(['is_free' => true]);
        $this->assertRefusedThenClean(self::ACCOUNTS.'2026_10_29_000007_record_free_bucket_on_invoice_items.php',
            'provider_billing_invoice_batch_items', 'is_free',
            fn () => DB::table('provider_billing_invoice_batch_items')->delete());
    }

    public function test_commercial_activations_keep_their_schema(): void
    {
        DB::table('intake_activation_jobs')->insert($this->activationJob());
        $this->assertRefusedThenClean(self::INTAKE.'2026_10_28_000001_add_commercial_activation_snapshot.php',
            'intake_activation_jobs', 'commercial_plan_name_snapshot',
            fn () => DB::table('intake_activation_jobs')->delete());
    }

    public function test_scheduled_plan_changes_keep_their_check(): void
    {
        DB::table('intake_plan_change_executions')->insert([
            'public_id' => (string) str()->uuid(), 'correlation_id' => (string) str()->uuid(), 'submission_id' => 9101,
            'submission_reference' => 'PLN9101', 'command_revision' => 0, 'current_package' => '100gb', 'target_package' => 'unlimited',
            'account_number' => '9101', 'state' => 'scheduled', 'active_slot' => 1,
            'claimed_at' => now(), 'lease_expires_at' => now()->addMinutes(5), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $migration = require base_path(self::INTAKE.'2026_10_29_000004_allow_scheduled_plan_change_executions.php');
        try {
            $migration->down();
            $this->fail('the CHECK was narrowed under a scheduled execution');
        } catch (RuntimeException $refused) {
            $this->assertStringContainsString('Scheduled plan-change executions exist', $refused->getMessage());
        }
        $this->assertSame(1, DB::table('intake_plan_change_executions')->where('state', 'scheduled')->count());

        // Without one, the narrower CHECK goes back on and comes off again.
        DB::table('intake_plan_change_executions')->delete();
        $migration->down();
        $migration->up();
        $this->assertSame(0, DB::table('intake_plan_change_executions')->count());
    }

    /** @param \Closure(): mixed $clear */
    private function assertRefusedThenClean(string $path, string $table, string $column, \Closure $clear): void
    {
        $migration = require base_path($path);
        $before = DB::table($table)->count();
        try {
            $migration->down();
            $this->fail("{$path} rolled back over its evidence");
        } catch (RuntimeException $refused) {
            $this->assertStringContainsString('retain this additive schema', $refused->getMessage());
        }
        $this->assertTrue(Schema::hasColumn($table, $column), 'the refusal dropped the column');
        $this->assertSame($before, DB::table($table)->count(), 'the refusal changed the rows');

        // Control: without the evidence the rollback runs, and the migration
        // again — restored whatever an assertion says, so a failure here does
        // not leave the next test a schema without the column.
        $clear();
        $migration->down();
        try {
            $this->assertFalse(Schema::hasColumn($table, $column));
        } finally {
            $migration->up();
        }
        $this->assertTrue(Schema::hasColumn($table, $column));
    }

    /** @param array<string,mixed> $columns */
    private function invoiceItem(array $columns): void
    {
        DB::table('provider_billing_invoice_batch_items')->insert($columns + [
            'batch_id' => 9001, 'provider_billing_entry_id' => 9001,
            'billing_fingerprint' => str_repeat('a', 64), 'master_data_fingerprint' => str_repeat('b', 64),
            'customer_due_usd' => '65.00', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** @return array<string,mixed> */
    private function activationJob(): array
    {
        $columns = collect(Schema::getColumns('intake_activation_jobs'))
            ->reject(fn (array $c): bool => $c['nullable'] || $c['default'] !== null || $c['auto_increment'])
            ->pluck('type_name', 'name');
        $row = [];
        foreach ($columns as $name => $type) {
            $row[$name] = match (true) {
                str_contains($type, 'int') => 1,
                str_contains($type, 'time') || $type === 'date' => now(),
                default => 'x',
            };
        }

        return ['package' => 'commercial', 'commercial_plan_id' => 1, 'status' => 'cancelled', 'active_slot' => null,
            'device_type' => 'standard', 'identifier_type' => 'serial'] + $row;
    }
}
