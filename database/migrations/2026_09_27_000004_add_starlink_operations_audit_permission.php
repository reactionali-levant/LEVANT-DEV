<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Who may read «سجل عمليات Starlink».
 *
 * A read permission of its own, because the page answers a question no other
 * key covers: which employee paused, reactivated or re-billed which account,
 * and what changed on Starlink that nobody recorded. That is an investigation
 * surface. `starlink-operations.use` is the permission to OPERATE, held by
 * every employee, and reading everybody's operations is not part of it.
 *
 * Seeded to `admin` only. Role-grantable rather than EXPLICIT_ONLY, like
 * `telegram-account-lookup.audit.view`, the other operational audit page: it
 * writes nothing, and an administrator may still give it to one named person,
 * or withhold it from one, on the access page. `billing` can never hold it —
 * the role is an allow-list and this key is not on it.
 */
return new class extends Migration
{
    private const KEY = 'starlink-operations.audit.view';

    /** @var list<string> */
    private const ROLES = ['admin'];

    public function up(): void
    {
        $now = now();

        DB::table('platform_permissions')->insertOrIgnore([
            ['key' => self::KEY, 'created_at' => $now, 'updated_at' => $now],
        ]);

        $id = DB::table('platform_permissions')->where('key', self::KEY)->value('id');
        if ($id === null) {
            return;
        }

        DB::table('platform_role_permissions')->insertOrIgnore(array_map(
            static fn (string $role): array => [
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
        $id = DB::table('platform_permissions')->where('key', self::KEY)->value('id');
        if ($id === null) {
            return;
        }

        DB::table('platform_role_permissions')->where('permission_id', $id)->delete();
        DB::table('platform_user_permissions')->where('permission_id', $id)->delete();
        DB::table('platform_permissions')->where('id', $id)->delete();
    }
};
