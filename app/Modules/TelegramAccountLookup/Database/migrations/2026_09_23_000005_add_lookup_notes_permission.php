<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * `telegram-account-lookup.notes.view` — may an account's notes reach this
 * person on the lookup card.
 *
 * Seeded to exactly the two roles whose card already carried notes, so this
 * deploy changes nothing anybody sees: the classification supervisor and the
 * sender keep them, and an administrator or an employee — whose fuller card
 * never carried them — still does not. The owner turns it on for other roles
 * or people from «إدارة الأدوار والصلاحيات».
 *
 * `billing` cannot hold it (not in BILLING_ALLOWED) and never reaches the
 * lookup bot anyway.
 */
return new class extends Migration
{
    private const KEY = 'telegram-account-lookup.notes.view';

    /** @var list<string> */
    private const ROLES = ['classification_supervisor', 'sender'];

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

        DB::table('platform_user_permissions')->where('permission_id', $id)->delete();
        DB::table('platform_role_permissions')->where('permission_id', $id)->delete();
        DB::table('platform_permissions')->where('id', $id)->delete();
    }
};
