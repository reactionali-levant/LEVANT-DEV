<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * `starlink-plans.manage` — a named person may manage the dynamic commercial
 * plan catalog (Phase 1 foundation): create plans, set versioned selling
 * prices, map them to Starlink products, and move them through their lifecycle.
 *
 * ## Seeded to nobody
 *
 * EXPLICIT_ONLY: no role confers it, `admin` included, because setting a
 * selling price is a money decision. The owner grants it after deployment:
 *   php artisan platform:grant-explicit-permission <email|id> starlink-plans.manage
 * or from the person's page under «الصلاحيات الفعلية».
 *
 * Idempotent: inserted or ignored, so a re-run changes nothing.
 */
return new class extends Migration
{
    private const KEY = 'starlink-plans.manage';

    public function up(): void
    {
        $now = now();

        DB::table('platform_permissions')->insertOrIgnore([
            ['key' => self::KEY, 'created_at' => $now, 'updated_at' => $now],
        ]);
    }

    public function down(): void
    {
        $id = DB::table('platform_permissions')->where('key', self::KEY)->value('id');
        if ($id === null) {
            return;
        }

        DB::table('platform_user_permissions')->where('permission_id', $id)->delete();
        DB::table('platform_role_permissions')->where('permission_id', $id)->delete();
        DB::table('platform_permissions')->where('id', $id)->delete();
    }
};
