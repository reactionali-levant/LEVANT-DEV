<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Take the Replace All permission out of the database with the feature.
 *
 * `starlink-accounts.import.replace` is EXPLICIT_ONLY, so it exists as
 * per-user grants rather than role rows. Leaving those behind would mean a
 * permission nothing checks, held by named people, which reads on an audit as a
 * capability somebody has.
 *
 * Why the capability went at all is on `AccountImportBatch::MODE_REPLACE_ALL`.
 * The short version: Smart Import accepted the mode and did nothing with it, so
 * an operator who chose it believed they had replaced the estate and had
 * performed an upsert. The classic importer's implementation was correct, but a
 * destructive whole-dataset operation is not something to keep alive as a third
 * option in a dropdown for a business that imports once.
 *
 * ## This is not reversible, and `down()` says so honestly
 *
 * Restoring the key would recreate a permission with no code behind it. The
 * grants themselves cannot be restored — this migration is where the record of
 * who held it ends, which is why it is written down here instead.
 *
 * No account row, import batch, journal entry or audit event is touched. History
 * of past imports stays exactly as it was, including batches whose mode column
 * still reads `replace_all`.
 */
return new class extends Migration
{
    private const PERMISSION = 'starlink-accounts.import.replace';

    public function up(): void
    {
        $id = DB::table('platform_permissions')->where('key', self::PERMISSION)->value('id');
        if ($id === null) {
            return;
        }

        // Recorded before deletion. An audit asking "who could replace the
        // account table" after this runs has nothing left to read otherwise.
        $holders = DB::table('platform_user_permissions')->where('permission_id', $id)->count();
        $roles = DB::table('platform_role_permissions')->where('permission_id', $id)->count();

        DB::table('audit_events')->insert([
            'occurred_at' => now(),
            'module' => 'starlink',
            'action' => 'accounts.import.replace_removed',
            'result' => 'success',
            'actor_user_id' => null,
            'metadata' => json_encode([
                'permission' => self::PERMISSION,
                'user_grants_removed' => $holders,
                'role_grants_removed' => $roles,
            ], JSON_UNESCAPED_UNICODE),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('platform_user_permissions')->where('permission_id', $id)->delete();
        DB::table('platform_role_permissions')->where('permission_id', $id)->delete();
        DB::table('platform_permissions')->where('id', $id)->delete();
    }

    public function down(): void
    {
        // Deliberately empty.
        //
        // Recreating the key would put a permission back that no code reads, and
        // the grants it belonged to are gone. A rollback that restores a name
        // without its meaning is worse than one that admits it cannot.
    }
};
