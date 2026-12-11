<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Optional Telegram chat ID stored on the invite record. Lets the inviter
 * pre-bind a chat ID to the new account; the link is only realised when
 * the invite is accepted (and the user row is created).
 *
 * Not unique here on purpose — uniqueness is enforced on `users` (the
 * canonical store). Two open invites accidentally pointing at the same
 * chat ID would simply race for the link and the second acceptance
 * would fall back to no-link rather than fail the whole invite.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('user_invites', function (Blueprint $table): void {
            $table->string('telegram_chat_id', 32)->nullable()->after('role');
        });
    }

    public function down(): void
    {
        Schema::table('user_invites', function (Blueprint $table): void {
            $table->dropColumn('telegram_chat_id');
        });
    }
};
