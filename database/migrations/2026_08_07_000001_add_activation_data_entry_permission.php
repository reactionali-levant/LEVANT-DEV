<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * One permission for completing the provider details of an activated account.
 *
 * A dedicated employee receives the provider's confirmation — account id, kit,
 * serial, terminal, billing and the financial value — and enters it against the
 * account the activation workflow already created. That is a distinct job from
 * activating, from importing and from editing accounts, and until now there was
 * no key that described it.
 *
 * ## A permission, not a role
 *
 * Deliberately. The people who do this are already `employee` or `admin`; what
 * varies is whether this particular person does this particular job. A role
 * would force that decision to be made for everybody who shares the role, and
 * would have to be kept in step with every other permission an employee holds.
 *
 * ## Explicit-only
 *
 * It is granted per user through the existing permissions screen, and no role
 * carries it. The work touches provider identifiers and a financial amount on
 * accounts the holder can otherwise only read, so "who exactly" is a decision
 * somebody should have to make on purpose and be able to see afterwards.
 *
 * The same key governs both surfaces — the website page and the structured
 * Telegram message. There is no second rule for the chat: the bot resolves a
 * chat id to a platform user and asks this same question. A chat id on its own
 * authorises nothing.
 *
 * ## Rollback
 *
 * Reversing this removes the key and every grant of it, which closes both
 * surfaces rather than opening them — the guard reads `allows()`, and an
 * unknown key is refused for everybody. Safe on its own, unlike the paired
 * devices migration next to it.
 */
return new class extends Migration
{
    private const PERMISSION = 'accounts.activation-data-entry.manage';

    public function up(): void
    {
        $now = now();

        DB::table('platform_permissions')->insertOrIgnore([
            ['key' => self::PERMISSION, 'created_at' => $now, 'updated_at' => $now],
        ]);

        // No `platform_role_permissions` rows on purpose. The key is
        // explicit-only in `PlatformPermissionService`, so a role row would be
        // ignored by `allows()` and would only mislead somebody reading the
        // table.
    }

    public function down(): void
    {
        $id = DB::table('platform_permissions')->where('key', self::PERMISSION)->value('id');
        if ($id === null) {
            return;
        }

        DB::table('platform_user_permissions')->where('permission_id', $id)->delete();
        DB::table('platform_permissions')->where('id', $id)->delete();
    }
};
