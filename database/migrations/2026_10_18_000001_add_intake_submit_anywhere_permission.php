<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * `starlink-intake.requests.submit-anywhere` — a named person may file an
 * Intake request for any active destination in the estate.
 *
 * The owner wants to be able to put this on one person: somebody who already
 * files requests (a Sender, a Classification Supervisor, an Operator) and has
 * to file them for branches their own assignment does not cover. It widens
 * where they may file and nothing else — no account view, no approval, no
 * Operator work (`PlatformPermissionService::INTAKE_REQUESTS_SUBMIT_ANYWHERE`).
 *
 * ## Seeded to nobody
 *
 * EXPLICIT_ONLY: no role confers it, `admin` included, and no user is given
 * it here — this migration cannot know who the owner means, and the owner
 * grants it after deployment:
 *   php artisan platform:grant-explicit-permission <email|id> starlink-intake.requests.submit-anywhere
 * or from the person's page under «الصلاحيات الفعلية».
 *
 * Idempotent: the key is inserted or ignored, so a re-run or a database that
 * already holds it changes nothing.
 */
return new class extends Migration
{
    private const KEY = 'starlink-intake.requests.submit-anywhere';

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

        // The per-person grants first: they are the whole point of an
        // EXPLICIT_ONLY key, and naming them says what is being withdrawn
        // rather than leaving it to the foreign key.
        DB::table('platform_user_permissions')->where('permission_id', $id)->delete();
        DB::table('platform_role_permissions')->where('permission_id', $id)->delete();
        DB::table('platform_permissions')->where('id', $id)->delete();
    }
};
