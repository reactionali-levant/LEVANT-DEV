<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What a data-block (Priority) execution grants: its kind, the blocks it may
 * write, the frozen quote it applies on verification and the pool it names
 * (owner, 2026-10-31). Built behind `PLANS_DATA_BLOCK_WRITES_ENABLED`, which is
 * off: until it is turned on after an owner-authorised real-provider test, no
 * row ever carries these columns.
 *
 * A change of monthly blocks keeps the SAME plan, so MySQL's package CHECK —
 * which demanded two different plans for every commercial execution — admits
 * equal plans for `data_block_recurring` alone. `IS NOT NULL` is spelled out:
 * a CHECK that evaluates to NULL passes.
 *
 * MySQL DDL is not transactional, so the columns come first and the old
 * CHECK is swapped for the new one in ONE statement: a failure leaves either
 * the old CHECK or the new one, never a table with neither.
 */
return new class extends Migration
{
    private const LEGACY = "(current_plan_id IS NULL AND target_plan_id IS NULL AND current_package IS NOT NULL AND target_package IS NOT NULL AND current_package IN ('100gb','unlimited') AND target_package IN ('100gb','unlimited') AND current_package <> target_package)";

    public function up(): void
    {
        Schema::table('intake_plan_change_executions', function (Blueprint $table): void {
            // null: a product change (every execution before this); else
            // data_block_switch | data_block_recurring.
            $table->string('execution_kind', 32)->nullable();
            // [{product_id, count}] — the configuration's blocks, from its quote.
            $table->json('target_blocks')->nullable();
            // Quotes are undeletable; an execution keeps the one it applies.
            $table->foreignId('commercial_price_quote_id')->nullable()
                ->constrained('commercial_price_quotes', 'id', 'ipce_quote_fk')->restrictOnDelete();
            $table->string('data_pool_id', 64)->nullable();
        });
        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE intake_plan_change_executions DROP CHECK intake_plan_exec_package_chk, '
                ."ADD CONSTRAINT intake_plan_exec_package_chk CHECK ((current_plan_id IS NOT NULL AND target_plan_id IS NOT NULL AND current_package IS NULL AND target_package IS NULL AND (current_plan_id <> target_plan_id OR (execution_kind IS NOT NULL AND execution_kind = 'data_block_recurring'))) OR ".self::LEGACY.'), '
                ."ADD CONSTRAINT intake_plan_exec_kind_chk CHECK (execution_kind IS NULL OR execution_kind IN ('data_block_switch','data_block_recurring'))");
        }
    }

    public function down(): void
    {
        // A data-block execution is durable write evidence: never dropped to
        // fit the older schema.
        if (DB::table('intake_plan_change_executions')->whereNotNull('execution_kind')->exists()) {
            throw new RuntimeException('Data-block executions exist; retain this additive schema during rollback.');
        }
        if (DB::getDriverName() === 'mysql') {
            // Back to two different plans for every commercial execution, in
            // one statement, before the column the new CHECK names goes.
            DB::statement('ALTER TABLE intake_plan_change_executions DROP CHECK intake_plan_exec_kind_chk, DROP CHECK intake_plan_exec_package_chk, '
                .'ADD CONSTRAINT intake_plan_exec_package_chk CHECK ((current_plan_id IS NOT NULL AND target_plan_id IS NOT NULL AND current_plan_id <> target_plan_id AND current_package IS NULL AND target_package IS NULL) OR '.self::LEGACY.')');
        }
        Schema::table('intake_plan_change_executions', function (Blueprint $table): void {
            if (DB::getDriverName() === 'sqlite') {
                $table->dropForeign(['commercial_price_quote_id']);
            } else {
                $table->dropForeign('ipce_quote_fk');
            }
            $table->dropColumn(['execution_kind', 'target_blocks', 'commercial_price_quote_id', 'data_pool_id']);
        });
    }
};
