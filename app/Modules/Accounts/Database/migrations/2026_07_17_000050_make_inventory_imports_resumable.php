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
        Schema::table('starlink_inventory_import_previews', function (Blueprint $table): void {
            $table->string('status', 16)->default('pending')->after('import_mode')->index();
            $table->timestamp('processing_started_at')->nullable()->after('status');
            $table->foreignId('processing_by_user_id')->nullable()->after('processing_started_at')->constrained('users')->nullOnDelete();
            $table->char('processing_claim_id', 32)->nullable()->after('processing_by_user_id');
            $table->timestamp('completed_at')->nullable()->after('processing_claim_id');
            $table->timestamp('failed_at')->nullable()->after('completed_at');
            $table->unsignedInteger('last_completed_chunk')->default(0)->after('failed_at');
            $table->unsignedInteger('last_completed_row')->default(0)->after('last_completed_chunk');
            $table->unsignedInteger('inserted_count')->default(0)->after('last_completed_row');
            $table->unsignedInteger('updated_count')->default(0)->after('inserted_count');
            $table->unsignedInteger('skipped_count')->default(0)->after('updated_count');
            $table->unsignedInteger('error_count')->default(0)->after('skipped_count');
            $table->string('failure_code', 64)->nullable()->after('error_count');
            $table->json('result_summary')->nullable()->after('failure_code');
            $table->index(['status', 'processing_started_at', 'id'], 'starlink_import_processing_recovery_idx');
        });
        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE starlink_inventory_import_previews ADD CONSTRAINT starlink_import_status_chk CHECK (status IN ('pending','processing','completed','failed'))");
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE starlink_inventory_import_previews DROP CHECK starlink_import_status_chk');
        }
        Schema::table('starlink_inventory_import_previews', function (Blueprint $table): void {
            $table->dropForeign(['processing_by_user_id']);
            $table->dropIndex('starlink_import_processing_recovery_idx');
            $table->dropIndex(['status']);
            $table->dropColumn([
                'status', 'processing_started_at', 'processing_by_user_id', 'processing_claim_id', 'completed_at', 'failed_at',
                'last_completed_chunk', 'last_completed_row', 'inserted_count', 'updated_count',
                'skipped_count', 'error_count', 'failure_code', 'result_summary',
            ]);
        });
    }
};
