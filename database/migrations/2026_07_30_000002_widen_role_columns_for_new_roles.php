<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Make room for `classification_supervisor`.
 *
 * `users.role` and `user_invites.role` were both declared `string(16)` when the
 * model was admin/employee. The longest new role name is 24 characters, so on
 * MySQL an insert would be refused in strict mode and silently truncated
 * without it — and a truncated role is a role that matches nothing, which fails
 * closed but is impossible to diagnose from the symptom.
 *
 * Both columns are widened because an invitation carries the role it will apply
 * on acceptance; widening only `users` would let an invitation be created that
 * cannot be accepted.
 *
 * `platform_role_permissions.role` is already `string(32)` and is left alone.
 *
 * This is a widening only. No row is read, written or deleted, no default
 * changes, and every existing value stays valid — so no user changes role.
 * `down()` narrows back to 16, which is safe precisely because this migration
 * does not create any value longer than that; a rollback after new-role users
 * exist would be refused by the database rather than truncate them, which is
 * the correct failure.
 */
return new class extends Migration
{
    private const WIDE = 32;

    private const NARROW = 16;

    public function up(): void
    {
        $this->setRoleLength(self::WIDE);
    }

    public function down(): void
    {
        $this->setRoleLength(self::NARROW);
    }

    private function setRoleLength(int $length): void
    {
        // SQLite has no real VARCHAR length, so `change()` is a no-op there in
        // practice; it is still issued so both drivers take the same path and
        // the schema dump matches.
        Schema::table('users', function (Blueprint $table) use ($length): void {
            $table->string('role', $length)->default('employee')->change();
        });

        Schema::table('user_invites', function (Blueprint $table) use ($length): void {
            $table->string('role', $length)->change();
        });
    }
};
