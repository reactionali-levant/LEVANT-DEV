<?php

declare(strict_types=1);

namespace Tests\Feature\MySql;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

/**
 * The execution package CHECK on the engine that enforces it (0.17.0).
 *
 * A change of a Priority line's monthly blocks keeps its plan, so its
 * execution names the same plan twice. `intake_plan_exec_package_chk` exists
 * only on MySQL and refused equal plans for every commercial execution: the
 * SQLite suite would grant such a claim while production failed it at the
 * CHECK. Equal plans are admitted for `data_block_recurring` alone — a NULL
 * kind is spelled out, since a CHECK that evaluates to NULL passes — and the
 * rollback is run to the end.
 *
 * Foreign keys are switched off for the raw rows so that each statement
 * meets the CHECKs alone; the CHECKs are what is under test.
 */
final class MySqlDataBlockExecutionCheckTest extends TestCase
{
    private const MIGRATION = 'app/Modules/StarlinkIntake/Database/migrations/2026_10_31_000002_add_data_block_execution_fields.php';

    private static bool $migrated = false;

    private int $submission = 9000;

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
        DB::table('intake_plan_change_executions')->delete();
    }

    protected function tearDown(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::table('intake_plan_change_executions')->delete();
            DB::statement('SET FOREIGN_KEY_CHECKS=1');
        }
        parent::tearDown();
    }

    public function test_the_suite_is_actually_running_against_mysql(): void
    {
        $this->assertSame('mysql', DB::getDriverName());
    }

    public function test_equal_plans_are_admitted_for_a_monthly_block_change_alone(): void
    {
        $this->execution(['current_plan_id' => 9, 'target_plan_id' => 9, 'execution_kind' => 'data_block_recurring']);
        $this->execution(['current_plan_id' => 7, 'target_plan_id' => 9, 'execution_kind' => 'data_block_switch']);
        $this->execution(['current_plan_id' => 7, 'target_plan_id' => 9]);
        $this->execution(['current_package' => '100gb', 'target_package' => 'unlimited']);
        $this->assertSame(4, DB::table('intake_plan_change_executions')->count());

        foreach ([
            'a product change' => ['current_plan_id' => 9, 'target_plan_id' => 9],
            'a switch' => ['current_plan_id' => 9, 'target_plan_id' => 9, 'execution_kind' => 'data_block_switch'],
            'an unknown kind' => ['current_plan_id' => 7, 'target_plan_id' => 9, 'execution_kind' => 'data_block_anything'],
            'legacy packages with a kind' => ['current_package' => '100gb', 'target_package' => '100gb', 'execution_kind' => 'data_block_recurring'],
        ] as $case => $columns) {
            $this->assertRefused($columns, $case);
        }
        $this->assertSame(4, DB::table('intake_plan_change_executions')->count());
    }

    public function test_rollback_refuses_while_a_data_block_execution_exists_then_narrows_and_widens_again(): void
    {
        $migration = require base_path(self::MIGRATION);
        $this->execution(['current_plan_id' => 9, 'target_plan_id' => 9, 'execution_kind' => 'data_block_recurring']);

        try {
            $migration->down();
            $this->fail('the CHECK was narrowed under a data-block execution');
        } catch (RuntimeException $refused) {
            $this->assertStringContainsString('Data-block executions exist', $refused->getMessage());
        }
        $this->assertSame(1, DB::table('intake_plan_change_executions')->whereNotNull('execution_kind')->count(), 'the refusal changed the execution');

        DB::table('intake_plan_change_executions')->delete();
        $migration->down();
        try {
            $this->execution(['current_plan_id' => 9, 'target_plan_id' => 9]);
            $this->fail('equal plans were admitted after the rollback');
        } catch (QueryException) {
            // The older CHECK: two different plans for every commercial execution.
        }
        $this->execution(['current_plan_id' => 7, 'target_plan_id' => 9]);

        DB::table('intake_plan_change_executions')->delete();
        $migration->up();
        $this->execution(['current_plan_id' => 9, 'target_plan_id' => 9, 'execution_kind' => 'data_block_recurring']);
        $this->assertRefused(['current_plan_id' => 9, 'target_plan_id' => 9], 'a product change after the re-run');
    }

    /** @param array<string, mixed> $columns */
    private function assertRefused(array $columns, string $case): void
    {
        try {
            $this->execution($columns);
            $this->fail("the CHECK admitted {$case}");
        } catch (QueryException $refused) {
            $this->assertStringContainsString('3819', $refused->getMessage(), "{$case} failed for another reason");
        }
    }

    /** @param array<string, mixed> $columns */
    private function execution(array $columns): void
    {
        $this->submission++;
        DB::table('intake_plan_change_executions')->insert(array_merge([
            'public_id' => (string) Str::uuid(),
            'correlation_id' => (string) Str::uuid(),
            'submission_id' => $this->submission,
            'submission_reference' => 'PLN'.$this->submission,
            'command_revision' => 1,
            'current_package' => null,
            'target_package' => null,
            'account_number' => '2049',
            'state' => 'claimed',
            'active_slot' => 1,
            'claimed_at' => now(),
            'lease_expires_at' => now()->addMinutes(5),
            'created_at' => now(),
            'updated_at' => now(),
        ], $columns));
    }
}
