<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Moves the machine-critical allocation value into its own column.
 *
 * Before this migration `service_status` carried both meanings. Copying rather
 * than moving keeps `service_status` populated, which matters because the
 * existing two values (فعال / غير فعال) are also legitimate operational states
 * in the broader Levant Link domain that column now owns. Nothing is cleared,
 * so the migration is loss-free and its down() is a plain reset.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('starlink_accounts')
            ->whereNull('inventory_service_status')
            ->update(['inventory_service_status' => DB::raw('service_status')]);
    }

    public function down(): void
    {
        DB::table('starlink_accounts')->update(['inventory_service_status' => null]);
    }
};
