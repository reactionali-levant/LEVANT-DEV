<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A commercial New Activation writes `package = 'commercial'` onto the account
 * when it succeeds (`AccountPackage::COMMERCIAL`; the plan and its frozen price
 * live in their own columns). MySQL's `starlink_accounts_package_chk` still
 * allowed only the two legacy packages, so that success threw a CHECK
 * violation and left the request unactivated — the SQLite test suite never
 * saw it, because SQLite does not carry the constraint
 * (`2026_07_15_000020`). The activation-job CHECK was widened for the same
 * value in `2026_10_28_000001`; this widens the account's.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return;
        }
        DB::statement('ALTER TABLE starlink_accounts DROP CHECK starlink_accounts_package_chk');
        DB::statement("ALTER TABLE starlink_accounts ADD CONSTRAINT starlink_accounts_package_chk CHECK (package IS NULL OR package IN ('100gb', 'unlimited', 'commercial'))");
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return;
        }
        // An account activated on a commercial plan is real state; narrowing
        // the constraint under it would make the table unwritable for that row.
        if (DB::table('starlink_accounts')->where('package', 'commercial')->exists()) {
            throw new RuntimeException('Accounts carry the commercial package; retain this constraint during rollback.');
        }
        DB::statement('ALTER TABLE starlink_accounts DROP CHECK starlink_accounts_package_chk');
        DB::statement("ALTER TABLE starlink_accounts ADD CONSTRAINT starlink_accounts_package_chk CHECK (package IS NULL OR package IN ('100gb', 'unlimited'))");
    }
};
