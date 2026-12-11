<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A «تغيير الباقة» Data Entry item names the VERIFIED provider change it came
 * from (2026-10-22).
 *
 * A plan change owes the workbook a follow-up only once Starlink has read the
 * target package back (`intake_plan_change_executions.state = verified`), and
 * the page and the Telegram notice show the move from that execution's
 * `current_package` → `target_package` — evidence fixed at the claim, never the
 * account's mutable package. Null on every other operation.
 *
 * One item per request still comes from `ade_task_submission_operation_unique`
 * on `(submission_id, operation)`; this column says which execution proved it.
 * `nullOnDelete`: an execution is never deleted while its request exists
 * (its submission key is `restrictOnDelete`), so this only guards a manual
 * repair from leaving a dangling key.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('activation_data_entry_tasks', function (Blueprint $table): void {
            $table->foreignId('plan_change_execution_id')->nullable()->after('submission_id')
                ->constrained('intake_plan_change_executions', indexName: 'ade_task_plan_change_execution_fk')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('activation_data_entry_tasks', function (Blueprint $table): void {
            $table->dropForeign('ade_task_plan_change_execution_fk');
            $table->dropColumn('plan_change_execution_id');
        });
    }
};
