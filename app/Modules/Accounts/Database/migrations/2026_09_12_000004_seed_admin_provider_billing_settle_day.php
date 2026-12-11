<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Only an administrator may declare that LEVANT has paid the supplier.
 *
 * `provider-billing.settle-day` is seeded to `admin` and to nothing else.
 *
 * The role it is deliberately withheld from is `finance`, and that is worth
 * recording because it looks inconsistent at first glance: Finance already
 * holds `provider-billing.correct` and `provider-billing.delete`, so it can
 * restate and remove money on this very page. Those are claims about the
 * LEDGER — what the supplier told us they paid Starlink. This is a claim that a
 * transfer from LEVANT to an external party actually happened, and the person
 * who can assert that is the one who authorises it.
 *
 * `billing` — the external supplier — cannot reach it whatever this table says:
 * `PlatformPermissionService::BILLING_ALLOWED` is an allow-list and this key is
 * not on it, so `deniedToBilling()` refuses it before the role lookup runs.
 * They are the main AUDIENCE for the state and have no part in setting it.
 */
return new class extends Migration
{
    private const PERMISSION = 'provider-billing.settle-day';

    private const ROLE = 'admin';

    public function up(): void
    {
        $now = now();

        DB::table('platform_permissions')->insertOrIgnore([
            'key' => self::PERMISSION,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $id = DB::table('platform_permissions')->where('key', self::PERMISSION)->value('id');
        if ($id === null) {
            return;
        }

        DB::table('platform_role_permissions')->insertOrIgnore([
            'role' => self::ROLE,
            'permission_id' => $id,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    public function down(): void
    {
        $id = DB::table('platform_permissions')->where('key', self::PERMISSION)->value('id');
        if ($id === null) {
            return;
        }

        // The key is this migration's own, so both the binding and the row go.
        DB::table('platform_role_permissions')->where('permission_id', $id)->delete();
        DB::table('platform_user_permissions')->where('permission_id', $id)->delete();
        DB::table('platform_permissions')->where('id', $id)->delete();
    }
};
