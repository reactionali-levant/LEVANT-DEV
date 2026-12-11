<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The person half of the unified extension's operations gate.
 *
 * The extension gains two things it never had: it allocates a billing mailbox
 * through the server-side allocator, and it sends a report through our Telegram
 * credential. "The extension is paired" stops being sufficient authorization
 * for that, so there are two gates — the token's
 * `module.starlink.operations` ability, and this permission on the person the
 * token acts as. Each target account is then separately resolved through
 * `AccountScopeResolver`, so holding this is never "may operate every account".
 *
 * Seeded to `admin` and `employee`, and that is not a new product decision.
 * `2026_07_30_000003_seed_role_scope_foundation_permissions` gave `employee`
 * `starlink-accounts.view.all` on the recorded reasoning that "an employee is
 * an internal operator" — those are the people who run this extension.
 *
 * Deliberately withheld from `classification_supervisor` and `sender`: they
 * file requests, they do not operate Starlink. `billing` cannot hold it at all
 * — `PlatformPermissionService::deniedToBilling()` refuses that role the whole
 * account domain, and this key is inside it.
 */
return new class extends Migration
{
    private const KEY = 'starlink-operations.use';

    /** @var list<string> */
    private const ROLES = ['admin', 'employee'];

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

        // The role rows first: the foreign key cascades, but deleting them by
        // name states what is being withdrawn rather than relying on it.
        DB::table('platform_role_permissions')->where('permission_id', $id)->delete();
        DB::table('platform_permissions')->where('id', $id)->delete();
    }
};
