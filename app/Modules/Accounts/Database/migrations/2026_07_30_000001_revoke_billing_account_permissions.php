<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Billing is a requests-only role. Take back the account permissions it was
 * seeded with.
 *
 * Two earlier migrations granted them:
 *
 *   2026_07_17_000001  starlink-accounts.view                 (admin, employee, BILLING)
 *   2026_07_25_000005  starlink-accounts.sensitive-fields.view (admin, BILLING)
 *
 * Together they let an authenticated billing session read the whole hierarchy
 * administration surface — classifications, entities, distribution places,
 * their counts and structure — and receive the sensitive financial columns,
 * because every one of those endpoints gates on `starlink-accounts.view`.
 *
 * This migration removes the rows. `PlatformPermissionService` additionally
 * refuses any non-activation permission to the billing role regardless of what
 * is in these tables, so the invariant survives a future seed that re-adds one.
 *
 * Nothing here touches `starlink-intake.activations.view` or
 * `starlink-intake.activations.process`, which are what billing actually uses:
 * the Telegram activation workflow depends on neither of the revoked keys — the
 * whole StarlinkIntake module references no `starlink-accounts.*` permission.
 *
 * No user, invitation, password, TOTP enrolment or Telegram link is touched.
 */
return new class extends Migration
{
    private const ROLE = 'billing';

    /** @var list<string> */
    private const REVOKED = [
        'starlink-accounts.view',
        'starlink-accounts.sensitive-fields.view',
    ];

    public function up(): void
    {
        $ids = DB::table('platform_permissions')->whereIn('key', self::REVOKED)->pluck('id');
        if ($ids->isEmpty()) {
            return;
        }

        DB::table('platform_role_permissions')
            ->where('role', self::ROLE)
            ->whereIn('permission_id', $ids)
            ->delete();

        // A per-user grant would bypass the role table entirely. None of the
        // revoked keys is EXPLICIT_ONLY today, so there should be no rows —
        // clearing them for billing users anyway costs nothing and closes the
        // case where one was issued before a key changed tier.
        DB::table('platform_user_permissions')
            ->whereIn('permission_id', $ids)
            ->whereIn('user_id', DB::table('users')->where('role', self::ROLE)->pluck('id'))
            ->delete();
    }

    public function down(): void
    {
        $now = now();
        $ids = DB::table('platform_permissions')->whereIn('key', self::REVOKED)->pluck('id');

        DB::table('platform_role_permissions')->insertOrIgnore($ids->map(fn ($id): array => [
            'role' => self::ROLE,
            'permission_id' => $id,
            'created_at' => $now,
            'updated_at' => $now,
        ])->all());
    }
};
