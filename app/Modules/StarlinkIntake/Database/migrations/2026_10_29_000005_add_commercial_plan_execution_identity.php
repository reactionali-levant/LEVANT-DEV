<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE intake_plan_change_executions DROP CHECK intake_plan_exec_package_chk');
        }
        Schema::table('intake_plan_change_executions', function (Blueprint $table): void {
            $table->string('current_package', 16)->nullable()->change();
            $table->string('target_package', 16)->nullable()->change();
            $table->foreignId('current_plan_id')->nullable()->constrained('commercial_plans', 'id', 'ipce_current_plan_fk')->restrictOnDelete();
            $table->foreignId('target_plan_id')->nullable()->constrained('commercial_plans', 'id', 'ipce_target_plan_fk')->restrictOnDelete();
            $table->string('current_product_id', 128)->nullable();
            $table->json('commercial_selection')->nullable();
            $table->json('intent_snapshot')->nullable();
            $table->json('provider_eligibility')->nullable();
        });
        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE intake_plan_change_executions ADD CONSTRAINT intake_plan_exec_package_chk CHECK ((current_plan_id IS NOT NULL AND target_plan_id IS NOT NULL AND current_plan_id <> target_plan_id AND current_package IS NULL AND target_package IS NULL) OR (current_plan_id IS NULL AND target_plan_id IS NULL AND current_package IS NOT NULL AND target_package IS NOT NULL AND current_package IN ('100gb','unlimited') AND target_package IN ('100gb','unlimited') AND current_package <> target_package))");
        }
    }

    public function down(): void
    {
        // A commercial execution is durable write evidence. Never coerce or
        // delete it to fit the old two-plan schema during rollback.
        if (DB::table('intake_plan_change_executions')->whereNotNull('target_plan_id')->exists()) {
            throw new RuntimeException('Commercial executions exist; retain this additive schema during rollback.');
        }
        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE intake_plan_change_executions DROP CHECK intake_plan_exec_package_chk');
        }
        Schema::table('intake_plan_change_executions', function (Blueprint $table): void {
            if (DB::getDriverName() === 'sqlite') {
                $table->dropForeign(['current_plan_id']);
                $table->dropForeign(['target_plan_id']);
            } else {
                $table->dropForeign('ipce_current_plan_fk');
                $table->dropForeign('ipce_target_plan_fk');
            }
            $table->dropColumn(['current_plan_id', 'target_plan_id', 'current_product_id', 'commercial_selection', 'intent_snapshot', 'provider_eligibility']);
            $table->string('current_package', 16)->nullable(false)->change();
            $table->string('target_package', 16)->nullable(false)->change();
        });
        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE intake_plan_change_executions ADD CONSTRAINT intake_plan_exec_package_chk CHECK (current_package IN ('100gb','unlimited') AND target_package IN ('100gb','unlimited') AND current_package <> target_package)");
        }
    }
};
