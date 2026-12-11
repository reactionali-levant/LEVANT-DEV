<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A request conversation remembers who is acting and what they have chosen.
 *
 * `intake_conversations` carried a chat id, a command, a step and a free-form
 * `collected` bag. That is enough for a linear form and not enough for a
 * routing decision, for three reasons:
 *
 * - **The chat id is not the actor.** Authority comes from the platform user
 *   the chat resolves to, and it must be pinned at the start so a chat
 *   re-pointed at somebody else mid-conversation cannot finish under the
 *   previous person's assignments. Every step re-checks the user is still
 *   active and still assigned; this is what says *which* user to re-check.
 * - **A selection is a foreign key, not a string.** In `collected` a selected
 *   entity is a number in a JSON blob: nothing stops it naming a row that has
 *   since been deleted, and nothing catches a typo in the key. As columns they
 *   have real references and the deletion of an Entity cannot leave a
 *   conversation pointing at it.
 * - **Replay.** A Telegram callback button stays tappable forever. Without a
 *   version the same tap re-applies indefinitely; with one, a stale payload is
 *   recognisably stale.
 *
 * All nullable: a conversation that has not reached a step yet has not chosen
 * anything, and the routing columns are unused by the bot's other commands.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('intake_conversations', function (Blueprint $table): void {
            // The platform user this conversation is acting as. Not the chat —
            // the chat is how they arrived, this is who they are.
            $table->foreignId('acting_user_id')->nullable()->after('telegram_id')
                ->constrained('users')->nullOnDelete();

            /*
             * The destination, once chosen.
             *
             * RESTRICT rather than cascade or null: an Entity or a Place that
             * a live conversation has selected is one somebody is mid-way
             * through filing against, and silently emptying the selection would
             * turn "your branch was removed" into "you never chose anything".
             * Removing either is already a two-step act through the management
             * screens; this makes an in-flight conversation part of what has to
             * be resolved first.
             */
            $table->foreignId('selected_entity_id')->nullable()->after('acting_user_id')
                ->constrained('entities')->restrictOnDelete();
            $table->foreignId('selected_distribution_place_id')->nullable()->after('selected_entity_id')
                ->constrained('distribution_places')->restrictOnDelete();

            /*
             * Incremented on every accepted step.
             *
             * A Telegram inline button never expires on its own — the message
             * stays in the chat and stays tappable. The version is what a
             * callback payload is checked against, so tapping yesterday's
             * button is refused rather than silently re-applied on top of a
             * conversation that has moved on.
             */
            $table->unsignedInteger('state_version')->default(0)->after('step');

            $table->index('acting_user_id');
        });
    }

    public function down(): void
    {
        Schema::table('intake_conversations', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('acting_user_id');
            $table->dropConstrainedForeignId('selected_entity_id');
            $table->dropConstrainedForeignId('selected_distribution_place_id');
            $table->dropColumn('state_version');
        });
    }
};
