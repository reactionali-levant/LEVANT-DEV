<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The Telegram message id of the requester-facing confirmation.
 *
 * Stored so later status updates can arrive as visual REPLIES to the message
 * that told the requester "your request was filed" — a new message with its
 * own notification, threaded onto the one they already have, sent with
 * `allow_sending_without_reply` so a deleted original degrades to a plain
 * send rather than a failure.
 *
 * The value is the EFFECTIVE confirmation: the wizard message when the
 * closing edit succeeded, the fresh fallback message when the presenter had
 * to send one. Written post-commit and best-effort (`saveQuietly`); nullable
 * because every historic row and every web-filed request simply has no
 * anchor, and both degrade to today's behaviour. No index — only ever read
 * off an already-loaded submission row.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('intake_submissions', function (Blueprint $table): void {
            $table->unsignedBigInteger('confirmation_telegram_message_id')->nullable()->after('sender_username');
        });
    }

    public function down(): void
    {
        Schema::table('intake_submissions', function (Blueprint $table): void {
            $table->dropColumn('confirmation_telegram_message_id');
        });
    }
};
