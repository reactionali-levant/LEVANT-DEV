<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * `provider-billing.correct-full` — restating WHICH PAYMENT a row is.
 *
 * Full correction already exists as an endpoint. What it did not have was a key
 * of its own: it authorised on `provider-billing.correct` AND an unrestricted
 * view scope, which reads as a reasonable shorthand and is not one. It made
 * "may see every mailbox" silently confer "may rewrite which payment this row
 * is" — two different authorities, and the second is the one that moves money
 * between suppliers and between months.
 *
 * ## No roles
 *
 * Seeded to NOBODY, which is the point and is why this migration has no ROLES
 * list at all. The key is EXPLICIT_ONLY, so no role confers it — `admin`
 * included — and an administrator grants it to a named person with
 * `php artisan platform:grant-explicit-permission <email> provider-billing.correct-full`.
 *
 * `billing` — the external supplier — cannot hold it by any route. Restating an
 * amount is a supplier act; restating what the row IS is not.
 *
 * ## Expand, never contract, in one release
 *
 * Adding the key here does not revoke anything: `mayCorrectFully()` now also
 * requires it, so the correct rollout is grant-then-deploy. Anyone who relied
 * on the old derivation loses the endpoint until they are granted the key by
 * name, which is the intended narrowing and must be a deliberate list rather
 * than a guess — the grants are NOT issued here, because this migration cannot
 * know which production people should have them.
 */
return new class extends Migration
{
    private const KEY = 'provider-billing.correct-full';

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

        /*
         * The per-person grants go first. They are the whole point of an
         * EXPLICIT_ONLY key, and leaving them behind would orphan rows whose
         * permission no longer exists — the FK would cascade, but deleting them
         * by name states what is being withdrawn.
         */
        DB::table('platform_user_permissions')->where('permission_id', $id)->delete();
        DB::table('platform_role_permissions')->where('permission_id', $id)->delete();
        DB::table('platform_permissions')->where('id', $id)->delete();
    }
};
