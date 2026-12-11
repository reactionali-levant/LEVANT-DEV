<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A data-entry follow-up that a newer Starlink reading made stale.
 *
 * A completed stop owes Data Entry a workbook update «the device is stopped».
 * If a later clean, live Provider Sync reads the same line ACTIVE, that update
 * is no longer true — somebody reactivated it, at LEVANT or at Starlink — and
 * entering it would write a stop the estate no longer has. The same for a
 * reactivation that a sync then reads suspended. Such an item is neither
 * pending (nobody should do it) nor completed (nobody did): it is SUPERSEDED,
 * a third state, recorded with why and by which sync.
 *
 * Only lifecycle items: a new activation's item is the provider details, which
 * a sync delivers rather than contradicts, so `superseded` on a
 * `new_activation` row is refused by the schema as well as by the code.
 *
 * Additive. No existing row changes: nothing was superseded before this, and
 * `status` keeps its two old values for every row already in the table.
 *
 * `notice_chat_id` / `notice_message_id` record where the «🗂 استكمال بيانات»
 * Telegram notice landed, so a superseded item's notice can be edited to say
 * so instead of standing in the Data Entry topic as work to do.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('activation_data_entry_tasks', function (Blueprint $table): void {
            $table->timestamp('superseded_at')->nullable()->after('completed_by_user_id');
            $table->string('superseded_reason', 48)->nullable()->after('superseded_at');
            $table->unsignedBigInteger('superseded_by_user_id')->nullable()->after('superseded_reason');
            $table->foreign('superseded_by_user_id', 'ade_task_superseded_by_fk')
                ->references('id')->on('users')->nullOnDelete();
            $table->unsignedBigInteger('superseded_by_sync_run_id')->nullable()->after('superseded_by_user_id');
            $table->foreign('superseded_by_sync_run_id', 'ade_task_superseded_run_fk')
                ->references('id')->on('provider_sync_runs')->nullOnDelete();
            $table->string('superseded_correlation_id', 64)->nullable()->after('superseded_by_sync_run_id');
            $table->string('notice_chat_id', 32)->nullable()->after('superseded_correlation_id');
            $table->unsignedBigInteger('notice_message_id')->nullable()->after('notice_chat_id');
        });

        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE activation_data_entry_tasks ADD CONSTRAINT ade_task_superseded_chk CHECK (status <> 'superseded' OR (superseded_at IS NOT NULL AND superseded_reason IS NOT NULL AND operation <> 'new_activation'))");
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE activation_data_entry_tasks DROP CHECK ade_task_superseded_chk');
        }

        Schema::table('activation_data_entry_tasks', function (Blueprint $table): void {
            $table->dropForeign('ade_task_superseded_by_fk');
            $table->dropForeign('ade_task_superseded_run_fk');
        });
        Schema::table('activation_data_entry_tasks', function (Blueprint $table): void {
            $table->dropColumn([
                'superseded_at', 'superseded_reason', 'superseded_by_user_id', 'superseded_by_sync_run_id',
                'superseded_correlation_id', 'notice_chat_id', 'notice_message_id',
            ]);
        });
    }
};
