<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The role matrix for the scope foundation.
 *
 * Three things happen here, and only these three.
 *
 * **Employee gains global account visibility.** `starlink-accounts.view.all`
 * was seeded to `admin` alone, so an employee resolved through
 * `user_scope_grants` — and with no grant rows in practice, every employee
 * resolved to an empty scope. That is the "لا يوجد نطاق — لن تظهر له نتائج"
 * the lookup bot reports for most linked users. An employee is an internal
 * operator and is meant to see the whole table without anybody hand-issuing a
 * grant per branch.
 *
 * **Two new roles get their read permissions.** A classification supervisor and
 * a sender both need `starlink-accounts.view` and
 * `telegram-account-lookup.use`; what separates them from an employee is the
 * *scope* and the *projection*, both resolved server-side from their single
 * assignment — not a permission. `starlink-accounts.view.all` is deliberately
 * withheld from both, which is what keeps their scope bounded.
 *
 * **Three new permission keys** for capabilities the approved roadmap gives a
 * supervisor. They are defined and seeded now so the boundary exists before the
 * pages do; nothing reads them yet.
 *
 * What is NOT here, deliberately:
 *
 *  - `starlink-accounts.export` is EXPLICIT_ONLY and stays that way. Employee
 *    and supervisor export therefore remains a per-user grant. Seeding an
 *    EXPLICIT_ONLY key at role level would silently downgrade the widest
 *    data-egress channel in the system from "issued to a person" to "held by a
 *    job title".
 *  - Request-domain permissions. The Request Center phase defines its own
 *    vocabulary alongside its lifecycle; inventing key names for it here would
 *    almost certainly be renaming them later.
 *  - Anything for `billing`, which is requests-only and is additionally
 *    refused every non-activation permission by PlatformPermissionService.
 *
 * No existing user's role is read or changed by this migration.
 */
return new class extends Migration
{
    /** New keys this migration introduces. */
    private const NEW_PERMISSIONS = [
        'master-data.entities.manage.own-classification',
        'master-data.distribution-places.manage.own-classification',
        'senders.manage',
    ];

    /** permission key => roles that gain it. */
    private const GRANTS = [
        // Employee: the whole table, no grant rows required.
        'starlink-accounts.view.all' => ['employee'],

        // The two scoped roles: read + lookup, bounded by their assignment.
        'starlink-accounts.view' => ['classification_supervisor', 'sender'],
        'telegram-account-lookup.use' => ['classification_supervisor', 'sender'],

        // Supervisor-only, inside its own classification.
        'master-data.entities.manage.own-classification' => ['classification_supervisor'],
        'master-data.distribution-places.manage.own-classification' => ['classification_supervisor'],

        // Sender management: admin and employee anywhere, supervisor inside its
        // own classification. Enforced by the service, not by the key.
        'senders.manage' => ['admin', 'employee', 'classification_supervisor'],
    ];

    public function up(): void
    {
        $now = now();

        DB::table('platform_permissions')->insertOrIgnore(array_map(
            fn (string $key): array => ['key' => $key, 'created_at' => $now, 'updated_at' => $now],
            self::NEW_PERMISSIONS,
        ));

        $ids = DB::table('platform_permissions')
            ->whereIn('key', array_keys(self::GRANTS))
            ->pluck('id', 'key');

        $rows = [];
        foreach (self::GRANTS as $key => $roles) {
            if (! isset($ids[$key])) {
                continue;
            }
            foreach ($roles as $role) {
                $rows[] = ['role' => $role, 'permission_id' => $ids[$key], 'created_at' => $now, 'updated_at' => $now];
            }
        }

        DB::table('platform_role_permissions')->insertOrIgnore($rows);
    }

    public function down(): void
    {
        $ids = DB::table('platform_permissions')
            ->whereIn('key', array_keys(self::GRANTS))
            ->pluck('id', 'key');

        // Remove only the rows this migration added — an existing grant of the
        // same key to a role it already had must survive a rollback.
        foreach (self::GRANTS as $key => $roles) {
            if (! isset($ids[$key])) {
                continue;
            }
            DB::table('platform_role_permissions')
                ->where('permission_id', $ids[$key])
                ->whereIn('role', $roles)
                ->delete();
        }

        $newIds = DB::table('platform_permissions')->whereIn('key', self::NEW_PERMISSIONS)->pluck('id');
        DB::table('platform_user_permissions')->whereIn('permission_id', $newIds)->delete();
        DB::table('platform_permissions')->whereIn('id', $newIds)->delete();
    }
};
