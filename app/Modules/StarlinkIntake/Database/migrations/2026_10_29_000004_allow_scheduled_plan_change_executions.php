<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // The execution table predates this migration and may already exist on
        // upgraded installations. Its original MySQL CHECK must be extended
        // here too; editing the create-table migration alone would not change
        // a deployed schema. SQLite does not add this constraint in the base
        // migration and therefore needs no operation here.
        if (DB::getDriverName() !== 'mysql') {
            return;
        }

        DB::statement('ALTER TABLE intake_plan_change_executions DROP CHECK intake_plan_exec_state_chk');
        DB::statement("ALTER TABLE intake_plan_change_executions ADD CONSTRAINT intake_plan_exec_state_chk CHECK (state IN ('claimed','verified','verification_unknown','scheduled','refused'))");
    }

    public function down(): void
    {
        // A scheduled execution is a write Starlink accepted: the narrower
        // CHECK could not be added under it, and MySQL's DDL would stop
        // half-way with no CHECK at all. Refused first, on every engine.
        if (DB::table('intake_plan_change_executions')->where('state', 'scheduled')->exists()) {
            throw new RuntimeException('Scheduled plan-change executions exist; retain this additive schema during rollback.');
        }
        if (DB::getDriverName() !== 'mysql') {
            return;
        }

        DB::statement('ALTER TABLE intake_plan_change_executions DROP CHECK intake_plan_exec_state_chk');
        DB::statement("ALTER TABLE intake_plan_change_executions ADD CONSTRAINT intake_plan_exec_state_chk CHECK (state IN ('claimed','verified','verification_unknown','refused'))");
    }
};
