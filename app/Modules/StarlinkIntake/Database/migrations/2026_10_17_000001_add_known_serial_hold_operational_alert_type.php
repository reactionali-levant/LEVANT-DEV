<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Widens the operational-alert CHECK for the `known_serial_hold` type.
 *
 * A held «الايميل مستخدم» on a known serial needs a person, and it was told to
 * the Classification's Operators. New Activation is not Operator work
 * (2026-10-17), so it goes to the operational-alert recipients instead. Same
 * widening pattern as `2026_08_22_000003` — the CHECK enumerates the enum, so
 * a new case is a new migration. SQLite has no such CHECK.
 */
return new class extends Migration
{
    private const BASE = "'waiting_for_account','missing_destinations','incomplete_data',"
        ."'activation_delivery_failed','billing_delivery_failed','telegram_uncertain',"
        ."'button_cleanup_failed','failure_dm_failed','invalid_relationship',"
        ."'permission_denied','recovery_retry_exhausted','import_conflict_threshold',"
        ."'integrity_check_blocker','rollout_readiness_blocker','serial_duplicate'";

    public function up(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return;
        }

        DB::statement('ALTER TABLE intake_operational_alert_deliveries DROP CHECK intake_operational_alert_type_chk');
        DB::statement(
            'ALTER TABLE intake_operational_alert_deliveries ADD CONSTRAINT intake_operational_alert_type_chk'
            .' CHECK (alert_type IN ('.self::BASE.",'known_serial_hold'))"
        );
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return;
        }

        // A delivery of this type is history the narrower CHECK cannot hold;
        // refused by name rather than deleted.
        $stranded = (int) DB::table('intake_operational_alert_deliveries')
            ->where('alert_type', 'known_serial_hold')
            ->count();
        if ($stranded > 0) {
            throw new RuntimeException(
                "Cannot narrow intake_operational_alert_type_chk: {$stranded} known_serial_hold delivery row(s) exist."
            );
        }

        DB::statement('ALTER TABLE intake_operational_alert_deliveries DROP CHECK intake_operational_alert_type_chk');
        DB::statement(
            'ALTER TABLE intake_operational_alert_deliveries ADD CONSTRAINT intake_operational_alert_type_chk'
            .' CHECK (alert_type IN ('.self::BASE.'))'
        );
    }
};
