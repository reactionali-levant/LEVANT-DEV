<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Widens the operational-alert CHECK for the `serial_duplicate` type.
 *
 * A refused approval for a duplicated serial tells the requester the
 * administration was informed; this alert type is that promise made durable.
 * Same widening pattern as `2026_07_17_000030` and `..._000040` — the CHECK
 * enumerates the enum, so a new case is a new migration.
 */
return new class extends Migration
{
    private const BASE = "'waiting_for_account','missing_destinations','incomplete_data',"
        ."'activation_delivery_failed','billing_delivery_failed','telegram_uncertain',"
        ."'button_cleanup_failed','failure_dm_failed','invalid_relationship',"
        ."'permission_denied','recovery_retry_exhausted','import_conflict_threshold',"
        ."'integrity_check_blocker','rollout_readiness_blocker'";

    public function up(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return;
        }

        DB::statement('ALTER TABLE intake_operational_alert_deliveries DROP CHECK intake_operational_alert_type_chk');
        DB::statement(
            'ALTER TABLE intake_operational_alert_deliveries ADD CONSTRAINT intake_operational_alert_type_chk'
            .' CHECK (alert_type IN ('.self::BASE.",'serial_duplicate'))"
        );
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return;
        }

        $stranded = (int) DB::table('intake_operational_alert_deliveries')
            ->where('alert_type', 'serial_duplicate')
            ->count();
        if ($stranded > 0) {
            throw new RuntimeException(
                "Cannot narrow intake_operational_alert_type_chk: {$stranded} serial_duplicate delivery row(s) exist."
            );
        }

        DB::statement('ALTER TABLE intake_operational_alert_deliveries DROP CHECK intake_operational_alert_type_chk');
        DB::statement(
            'ALTER TABLE intake_operational_alert_deliveries ADD CONSTRAINT intake_operational_alert_type_chk'
            .' CHECK (alert_type IN ('.self::BASE.'))'
        );
    }
};
