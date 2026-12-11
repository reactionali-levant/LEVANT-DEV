<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Permission keys for the unified account table.
 *
 * Role defaults follow the product decision: admin and employee do normal
 * account work (create/update/statuses/notes/colour/location); `billing` is
 * read-only by default and only additionally sees sensitive financial fields.
 * Destructive or authority-granting keys are seeded to no role at all — they
 * are explicit-only in PlatformPermissionService and must be granted per user.
 */
return new class extends Migration
{
    private const ROLE_GRANTABLE = [
        // Admins already see every account today; scoping them to grants would
        // hide the entire inventory the moment this ships. Employees and
        // billing get rows through hierarchy grants instead.
        'starlink-accounts.view.all' => ['admin'],
        'starlink-accounts.create' => ['admin', 'employee'],
        'starlink-accounts.update' => ['admin', 'employee'],
        'starlink-accounts.update.location' => ['admin', 'employee'],
        'starlink-accounts.availability.update' => ['admin', 'employee'],
        'starlink-accounts.service-status.update' => ['admin', 'employee'],
        'starlink-accounts.notes.update' => ['admin', 'employee'],
        'starlink-accounts.row-color.update' => ['admin', 'employee'],
        'starlink-accounts.sensitive-fields.view' => ['admin', 'billing'],
        'master-data.entities.manage' => ['admin'],
        'master-data.distribution-places.manage' => ['admin'],
        'telegram-account-lookup.use' => ['admin', 'employee'],
        'telegram-account-lookup.audit.view' => ['admin'],
    ];

    private const EXPLICIT_ONLY = [
        'starlink-accounts.delete',
        'starlink-accounts.import.insert',
        'starlink-accounts.import.upsert',
        'starlink-accounts.import.replace',
        'starlink-accounts.export',
        'starlink-accounts.scope-grants.manage',
        'master-data.classifications.manage',
    ];

    public function up(): void
    {
        $now = now();
        $keys = [...array_keys(self::ROLE_GRANTABLE), ...self::EXPLICIT_ONLY];

        DB::table('platform_permissions')->insertOrIgnore(array_map(
            fn (string $key): array => ['key' => $key, 'created_at' => $now, 'updated_at' => $now],
            $keys,
        ));

        $ids = DB::table('platform_permissions')->whereIn('key', $keys)->pluck('id', 'key');

        $rows = [];
        foreach (self::ROLE_GRANTABLE as $key => $roles) {
            foreach ($roles as $role) {
                $rows[] = [
                    'role' => $role,
                    'permission_id' => $ids[$key],
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
        }
        DB::table('platform_role_permissions')->insertOrIgnore($rows);
    }

    public function down(): void
    {
        $keys = [...array_keys(self::ROLE_GRANTABLE), ...self::EXPLICIT_ONLY];
        $ids = DB::table('platform_permissions')->whereIn('key', $keys)->pluck('id');

        DB::table('platform_user_permissions')->whereIn('permission_id', $ids)->delete();
        DB::table('platform_role_permissions')->whereIn('permission_id', $ids)->delete();
        DB::table('platform_permissions')->whereIn('id', $ids)->delete();
    }
};
