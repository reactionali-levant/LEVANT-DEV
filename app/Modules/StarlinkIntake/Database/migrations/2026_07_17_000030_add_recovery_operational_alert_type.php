<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const BASE = "'waiting_for_account','missing_destinations','incomplete_data','activation_delivery_failed','billing_delivery_failed','telegram_uncertain','button_cleanup_failed','failure_dm_failed','invalid_relationship','permission_denied'";

    public function up(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return;
        }
        DB::statement('ALTER TABLE intake_operational_alert_deliveries DROP CHECK intake_operational_alert_type_chk');
        DB::statement('ALTER TABLE intake_operational_alert_deliveries ADD CONSTRAINT intake_operational_alert_type_chk CHECK (alert_type IN ('.self::BASE.",'recovery_retry_exhausted'))");
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return;
        }
        DB::statement('ALTER TABLE intake_operational_alert_deliveries DROP CHECK intake_operational_alert_type_chk');
        DB::statement('ALTER TABLE intake_operational_alert_deliveries ADD CONSTRAINT intake_operational_alert_type_chk CHECK (alert_type IN ('.self::BASE.'))');
    }
};
