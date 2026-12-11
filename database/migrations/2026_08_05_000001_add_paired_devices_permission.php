<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A permission for paired devices, because there was none to check.
 *
 * `GET /extension-tokens`, `POST /pairing` and `DELETE /extension-tokens/{id}`
 * carried authentication, and the last two carried fresh 2FA, and none of the
 * three carried an authorization decision — no middleware, and nothing in
 * `ExtensionTokensController` or `PairingController` either. A sender could
 * call `POST /pairing`, whose own route comment calls it sensitive because it
 * mints a future bearer-token grant, and pair a browser extension to their
 * account.
 *
 * It passed every assertion in the suite. `RouteAuthorizationMatrixTest` checks
 * authentication and session freshness and never once checks authorization, so
 * an authenticated, 2FA-fresh, entirely unguarded endpoint was indistinguishable
 * from a correct one.
 *
 * ## Who holds it
 *
 * Admin, employee and billing — the roles that actually run the extension.
 *
 * Not `classification_supervisor`, not `sender`, not `operator`. Sender is the
 * reported case and is excluded by simply not being here; there is deliberately
 * no `role === 'sender'` check anywhere, because a deny-list has to be updated
 * every time a role is added and an allow-list does not.
 *
 * Billing additionally needs the key inside
 * `PlatformPermissionService::BILLING_ALLOWED`. That role is an allow-list, and
 * `deniedToBilling()` refuses anything missing from it before this table is
 * ever read — so a row here alone would have granted billing nothing, silently.
 *
 * No user row, password, TOTP enrolment, token or account row is read or
 * written here. Existing pairings are untouched: this decides who may create
 * the next one, not what already exists.
 */
return new class extends Migration
{
    private const PERMISSION = 'platform.paired-devices.manage';

    /** @var list<string> */
    private const ROLES = ['admin', 'employee', 'billing'];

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

        // Only what this migration introduced. Reversing it reopens the
        // endpoints to everybody, so the code guard has to come out with it —
        // this rollback is not safe on its own.
        DB::table('platform_role_permissions')
            ->where('permission_id', $id)
            ->whereIn('role', self::ROLES)
            ->delete();

        DB::table('platform_user_permissions')->where('permission_id', $id)->delete();
        DB::table('platform_permissions')->where('id', $id)->delete();
    }
};
