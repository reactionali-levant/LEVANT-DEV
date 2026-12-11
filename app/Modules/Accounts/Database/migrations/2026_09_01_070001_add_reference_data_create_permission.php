<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * `master-data.reference-data.create` — create reference data, and only create it.
 *
 * ## What it is for
 *
 * The workbook's "إنشاء البيانات المرجعية الناقصة" button. Data Entry receives
 * rows naming a تصنيف / جهة / جهة فرعية that does not exist yet, every day, and
 * creating those is the whole of what they need to do their job.
 *
 * ## Why an existing key would not do
 *
 * The audit that produced this migration measured it rather than assuming: an
 * `employee` — the role the Excel operator actually holds — has NONE of
 * `master-data.classifications.manage`, `…entities.manage`,
 * `…distribution-places.manage` or either `.own-classification` variant. The
 * preview answered `permission_denied` at every level and apply refused every
 * time. The feature was unusable by the only people meant to use it.
 *
 * The obvious repair is the wrong one. Each `…manage` key carries create AND
 * update AND deactivate for its level, plus the master-data administration
 * pages; `classifications.manage` is EXPLICIT_ONLY precisely because it is that
 * powerful. Granting one so somebody can ADD a branch also lets them rename or
 * retire every branch there is — an over-grant that stays invisible until it is
 * used.
 *
 * So: a key that means the four acts this workflow performs and nothing else —
 * create a Classification, create an Entity, create a Distribution Place, link
 * a Place to an Entity. `MasterDataService::update()`, `setActive()` and
 * `resolvePending()` do not consult it, and a holder is confined to their own
 * Classification when linking exactly as a scoped manager is.
 *
 * ## No role gets it
 *
 * EXPLICIT_ONLY, so it is seeded as a permission and granted to nobody. An
 * administrator gives it to a named person:
 *
 *   php artisan platform:grant-explicit-permission <email> master-data.reference-data.create
 *
 * That is deliberate. The people who do Excel data entry are a named few, not a
 * role, and the grant should be a decision somebody made about a person.
 */
return new class extends Migration
{
    private const KEY = 'master-data.reference-data.create';

    public function up(): void
    {
        DB::table('platform_permissions')->insertOrIgnore([
            'key' => self::KEY,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        $id = DB::table('platform_permissions')->where('key', self::KEY)->value('id');
        if ($id === null) {
            return;
        }

        // Both tables, or a rollback leaves a grant pointing at nothing.
        DB::table('platform_user_permissions')->where('permission_id', $id)->delete();
        DB::table('platform_role_permissions')->where('permission_id', $id)->delete();
        DB::table('platform_permissions')->where('id', $id)->delete();
    }
};
