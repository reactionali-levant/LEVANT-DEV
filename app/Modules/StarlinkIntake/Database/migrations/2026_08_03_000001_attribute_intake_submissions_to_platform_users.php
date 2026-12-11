<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Who filed this request, as a platform user.
 *
 * `intake_submissions` already records `sender_telegram_id` — a chat, not a
 * person. That was enough while every request arrived through Telegram: the
 * chat and the human were the same thing in practice, and the only reader was
 * the bot answering the same chat.
 *
 * It stops being enough the moment a sender can file from the web. A sender
 * with no linked chat has no `sender_telegram_id` worth storing, and `طلباتي`
 * has to show one person their own requests from both surfaces. Matching on a
 * chat id would answer "requests from this chat", which is a different question
 * and the wrong one — and matching on a name would be guessing.
 *
 * So the canonical answer gets its own column.
 *
 * Nullable, because every historical row predates it. They are filled in
 * afterwards by `intake:backfill-request-attribution --apply`, and only where
 * the compatibility sender resolves to exactly one platform user; the rest stay
 * null and are reported. Nothing is inferred from a label, a customer name or
 * the request contents.
 *
 * `nullOnDelete` matches every other user reference in this module and the
 * lifecycle behind it: `UsersController::destroy` hard-deletes after disabling,
 * and a deleted administrator must not take a year of request history with
 * them. Losing the attribution is recoverable; losing the request is not.
 *
 * No status, owner, approval or lifecycle column is touched.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('intake_submissions', function (Blueprint $table): void {
            $table->foreignId('created_by_user_id')->nullable()->after('sender_username')
                ->constrained('users')->nullOnDelete();
            // `طلباتي` reads exactly this column, newest first, for one user.
            $table->index(['created_by_user_id', 'id'], 'intake_submissions_creator_index');
        });
    }

    public function down(): void
    {
        $sqlite = Schema::getConnection()->getDriverName() === 'sqlite';

        Schema::table('intake_submissions', function (Blueprint $table) use ($sqlite): void {
            // Order matters, and it differs by engine.
            //
            // MySQL requires an index on a foreign-key column, so dropping the
            // index while the constraint still exists fails with error 1553 —
            // "needed in a foreign key constraint". The constraint has to go
            // first, then the index it was leaning on, then the column.
            //
            // SQLite has no such dependency but does refuse to drop a column an
            // index still references, so it wants the index gone first and has
            // no separate constraint to drop.
            if ($sqlite) {
                // SQLite rebuilds the table, so the constraint goes with the
                // column — but the index has to be gone before the column is.
                $table->dropIndex('intake_submissions_creator_index');
                $table->dropConstrainedForeignId('created_by_user_id');

                return;
            }

            $table->dropForeign(['created_by_user_id']);
            $table->dropIndex('intake_submissions_creator_index');
            $table->dropColumn('created_by_user_id');
        });
    }
};
