<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Export by role, without loosening the explicit one.
 *
 * `starlink-accounts.export` is EXPLICIT_ONLY and stays that way — it is the
 * key that can hand somebody a file they could not otherwise assemble, and that
 * remains a decision made about a person. But the approved role matrix says an
 * employee and a classification supervisor export as a matter of course, and
 * requiring an administrator to issue a per-user grant to every one of them is
 * not a default; it is a queue.
 *
 * So the capability is split. `starlink-accounts.export.scoped` is
 * role-grantable and permits *invoking* the export endpoint. It grants no rows
 * and no fields: AccountScopeResolver still decides which accounts, the
 * restricted projection still decides which columns, the activation-ready pool
 * is still excluded for a scoped role, and the sensitive financial columns
 * still require `starlink-accounts.sensitive-fields.view`. An employee
 * therefore exports the whole table because its scope is the whole table, and a
 * supervisor exports sixteen columns of one branch because that is what its
 * scope and projection already are.
 *
 * Not granted to `sender`, which has no export in the approved matrix, and not
 * to `billing`, which is requests-only — and which PlatformPermissionService
 * refuses every non-activation permission regardless of what is in this table.
 *
 * Admin is untouched: it keeps the explicit key and the path it already had.
 *
 * No user row, password, invitation, TOTP enrolment, Telegram link, hierarchy
 * assignment or account row is read or written here.
 */
return new class extends Migration
{
    private const PERMISSION = 'starlink-accounts.export.scoped';

    /** @var list<string> */
    private const ROLES = ['employee', 'classification_supervisor'];

    public function up(): void
    {
        $now = now();

        DB::table('platform_permissions')->insertOrIgnore([
            ['key' => self::PERMISSION, 'created_at' => $now, 'updated_at' => $now],
        ]);

        $id = DB::table('platform_permissions')->where('key', self::PERMISSION)->value('id');
        if ($id === null) {
            return;
        }

        DB::table('platform_role_permissions')->insertOrIgnore(array_map(
            fn (string $role): array => [
                'role' => $role,
                'permission_id' => $id,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            self::ROLES,
        ));
    }

    public function down(): void
    {
        $id = DB::table('platform_permissions')->where('key', self::PERMISSION)->value('id');
        if ($id === null) {
            return;
        }

        // Only what this migration introduced: its two role rows, any per-user
        // grant of this key, and the key itself. Nothing else is touched.
        DB::table('platform_role_permissions')
            ->where('permission_id', $id)
            ->whereIn('role', self::ROLES)
            ->delete();
        DB::table('platform_user_permissions')->where('permission_id', $id)->delete();
        DB::table('platform_permissions')->where('id', $id)->delete();
    }
};
