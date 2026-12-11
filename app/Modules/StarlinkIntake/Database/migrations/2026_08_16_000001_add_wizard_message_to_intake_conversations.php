<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which bot message the wizard is currently drawn on.
 *
 * Its own column rather than a key in `collected`. That bag is the sender's
 * answers — it is handed to `SenderRequestSubmissionService` as `$answers` and
 * becomes the request — so a Telegram message id living in it would travel into
 * business data and would have to be remembered and stripped at every
 * submission path. One nullable bigint is cheaper than that discipline.
 *
 * The chat id is not stored here: `intake_conversations.telegram_id` already
 * identifies the chat, and a second copy is a second thing to keep in step.
 *
 * Nullable because a conversation that predates this column, or one whose
 * message could not be edited, legitimately has no active wizard message. The
 * presenter treats null as "send a new one", which is also the correct
 * behaviour for every conversation open at deploy time.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('intake_conversations', function (Blueprint $table): void {
            $table->unsignedBigInteger('telegram_wizard_message_id')->nullable()->after('step');
        });
    }

    public function down(): void
    {
        // Safe: presentation state only. Dropping it makes every open
        // conversation send a fresh wizard message on its next step, which is
        // the same path a conversation from before this column takes.
        Schema::table('intake_conversations', function (Blueprint $table): void {
            $table->dropColumn('telegram_wizard_message_id');
        });
    }
};
