<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TYPES = "'waiting_for_account','missing_destinations','incomplete_data','activation_delivery_failed','billing_delivery_failed','telegram_uncertain','button_cleanup_failed','failure_dm_failed','invalid_relationship','permission_denied','recovery_retry_exhausted','import_conflict_threshold','integrity_check_blocker','rollout_readiness_blocker'";

    public function up(): void
    {
        Schema::table('intake_operational_alert_deliveries', function (Blueprint $table): void {
            $table->dropForeign(['submission_id']);
        });
        Schema::table('intake_operational_alert_deliveries', function (Blueprint $table): void {
            $table->unsignedBigInteger('submission_id')->nullable()->change();
            $table->foreign('submission_id')->references('id')->on('intake_submissions')->cascadeOnDelete();
        });
        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE intake_operational_alert_deliveries DROP CHECK intake_operational_alert_type_chk');
            DB::statement('ALTER TABLE intake_operational_alert_deliveries ADD CONSTRAINT intake_operational_alert_type_chk CHECK (alert_type IN ('.self::TYPES.'))');
        }
    }

    public function down(): void
    {
        DB::table('intake_operational_alert_deliveries')->whereNull('submission_id')->delete();
        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE intake_operational_alert_deliveries DROP CHECK intake_operational_alert_type_chk');
            DB::statement("ALTER TABLE intake_operational_alert_deliveries ADD CONSTRAINT intake_operational_alert_type_chk CHECK (alert_type IN ('waiting_for_account','missing_destinations','incomplete_data','activation_delivery_failed','billing_delivery_failed','telegram_uncertain','button_cleanup_failed','failure_dm_failed','invalid_relationship','permission_denied','recovery_retry_exhausted'))");
        }
        Schema::table('intake_operational_alert_deliveries', function (Blueprint $table): void {
            $table->dropForeign(['submission_id']);
        });
        Schema::table('intake_operational_alert_deliveries', function (Blueprint $table): void {
            $table->unsignedBigInteger('submission_id')->nullable(false)->change();
            $table->foreign('submission_id')->references('id')->on('intake_submissions')->cascadeOnDelete();
        });
    }
};
