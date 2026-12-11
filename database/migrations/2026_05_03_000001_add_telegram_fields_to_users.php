<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Move Telegram identity from a separate `telegram_users` table onto `users`
 * directly. This is the canonical source going forward — the bot reads
 * `users.telegram_chat_id` on every webhook hit, and admin link/unlink
 * mutates that column.
 *
 * Schema additions:
 *   users.telegram_chat_id        nullable, unique  — the Telegram chat ID
 *   users.telegram_linked_at      nullable          — when the link was set
 *   users.telegram_linked_by_user_id nullable       — admin actor on link
 *
 * Backfill rules:
 *   - Only real (non-placeholder) users get backfilled. The placeholder
 *     accounts created by the old seeder/CLI have email matching
 *     `telegram-NNN@local.invalid`; those stay untouched. Admins can later
 *     re-link the chat ID to a real employee via the admin UI.
 *   - Multiple legacy rows with the same telegram_id are not expected
 *     (column was unique), but if two legacy rows pointed at the same
 *     real user we keep only the first.
 *
 * The legacy `telegram_users` table itself is NOT dropped here — that's
 * a separate cleanup migration once we're confident the new flow is
 * stable in production. Until then it stays as legacy / for forensics.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->string('telegram_chat_id', 32)->nullable()->unique()->after('email');
            $table->timestamp('telegram_linked_at')->nullable()->after('telegram_chat_id');
            $table->unsignedBigInteger('telegram_linked_by_user_id')->nullable()->after('telegram_linked_at');
            // No FK on linked_by — admin user can be deleted later; we keep
            // the historical id even if the row goes away. Same pattern we
            // already use for invited_by_user_id.
        });

        // Backfill: copy active legacy telegram_users rows onto the matching
        // real user, skipping placeholder accounts.
        if (Schema::hasTable('telegram_users')) {
            $rows = DB::table('telegram_users')
                ->where('is_active', true)
                ->get(['user_id', 'telegram_id']);

            foreach ($rows as $row) {
                $user = DB::table('users')->where('id', $row->user_id)->first(['id', 'email', 'telegram_chat_id']);
                if (!$user) {
                    continue;
                }
                if ($user->telegram_chat_id !== null) {
                    continue; // already set
                }
                if (str_ends_with((string) $user->email, '@local.invalid')) {
                    // Placeholder — skip. Admin will re-link manually.
                    continue;
                }
                DB::table('users')->where('id', $user->id)->update([
                    'telegram_chat_id'   => (string) $row->telegram_id,
                    'telegram_linked_at' => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            // SQLite (used in tests) supports dropping multiple columns at
            // once, but only after the unique index is removed first.
            $table->dropUnique(['telegram_chat_id']);
            $table->dropColumn(['telegram_chat_id', 'telegram_linked_at', 'telegram_linked_by_user_id']);
        });
    }
};
