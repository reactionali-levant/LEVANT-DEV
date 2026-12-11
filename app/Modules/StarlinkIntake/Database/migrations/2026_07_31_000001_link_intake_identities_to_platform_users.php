<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Give the Telegram identity records a platform user, and a sender an entity.
 *
 * `intake_senders` and `intake_party_supervisors` are chat identities: a
 * Telegram id, a label, a classification. The approved model makes the platform
 * `User` the canonical human, so both tables gain a `user_id`, and a sender
 * additionally gains the `entity_id` it belongs to.
 *
 * Strictly additive. No row is created, moved, rewritten or deleted, no primary
 * key changes, and every deprecated party column stays exactly as it is —
 * `intake_submissions.approved_by_supervisor_id` and
 * `rejected_by_supervisor_id` point at `intake_party_supervisors.id`, so a
 * rebuilt supervisor table would silently detach every historical approval.
 * Contract cleanup belongs to the later release.
 *
 * All three columns are nullable for the compatibility window. The bot keeps
 * resolving `intake_senders.telegram_id` and knows nothing about any of this,
 * so a half-migrated estate keeps working; the verifier is what reports which
 * records are still incomplete.
 *
 * Deletion behaviour, chosen against the platform's actual user lifecycle
 * (`UsersController::destroy` hard-deletes a user after it has been disabled):
 *
 *  - `user_id` → **nullOnDelete**. Deleting a user must not take the Telegram
 *    allow-list entry, the supervisor row or its approval attribution with it.
 *    The record survives, unlinked, and the verifier reports it. `restrictOnDelete`
 *    would instead forbid ever deleting anyone who had once been a sender,
 *    which the platform does support.
 *  - `entity_id` → **restrictOnDelete**, matching every other reference to
 *    `entities`. An entity with senders attached must be reassigned, not
 *    silently removed under them.
 *
 * There is deliberately no backfill here. A migration cannot preview a match,
 * report a conflict or be re-run safely; `intake:report-platform-identities`
 * and `intake:backfill-platform-identities` do that work where it can be
 * inspected first. In particular, an entity can never be derived — a sender row
 * knows only its classification, and guessing which of its entities is meant
 * would invent an authorisation boundary.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('intake_senders', function (Blueprint $table): void {
            $table->foreignId('user_id')->nullable()->after('id')
                ->constrained('users')->nullOnDelete();
            $table->foreignId('entity_id')->nullable()->after('classification_id')
                ->constrained('entities')->restrictOnDelete();

            // Unique only among the rows that have one: many senders may be
            // unlinked during the rollout, and every SQL engine here treats
            // NULLs as distinct in a unique index.
            $table->unique('user_id', 'intake_senders_user_unique');
            $table->index('entity_id', 'intake_senders_entity_index');
        });

        Schema::table('intake_party_supervisors', function (Blueprint $table): void {
            $table->foreignId('user_id')->nullable()->after('id')
                ->constrained('users')->nullOnDelete();

            $table->unique('user_id', 'intake_supervisors_user_unique');
        });

        // What an accepted invitation still has to finish.
        //
        // The invitation itself is a platform concern and carries only an email,
        // a role and an optional chat id. The hierarchy an invited sender or
        // supervisor lands in has to survive from the moment the invite is
        // created to the moment somebody accepts it, and it does not belong in
        // the invite's own columns — so it lives here, one row per invitation.
        Schema::create('intake_identity_provisionings', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_invite_id')->unique()->constrained('user_invites')->cascadeOnDelete();
            $table->string('role', 32);
            $table->foreignId('classification_id')->nullable()->constrained('classifications')->restrictOnDelete();
            $table->foreignId('entity_id')->nullable()->constrained('entities')->restrictOnDelete();
            // An existing compatibility record this invitation should adopt,
            // rather than create a second one beside.
            $table->foreignId('intake_sender_id')->nullable()->constrained('intake_senders')->nullOnDelete();
            $table->foreignId('intake_party_supervisor_id')->nullable()->constrained('intake_party_supervisors')->nullOnDelete();
            $table->string('telegram_chat_id', 32)->nullable();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            // Set once, by the finalizer. Its presence is what makes a second
            // acceptance a no-op instead of a second assignment.
            $table->timestamp('completed_at')->nullable();
            $table->foreignId('completed_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['role', 'completed_at']);
        });
    }

    public function down(): void
    {
        // Drops only what up() added. No identity, user, invitation, assignment
        // or approval row is touched: the columns disappear, the records they
        // were attached to do not.
        Schema::dropIfExists('intake_identity_provisionings');

        // The two engines disagree about the order, and each refuses the
        // other's:
        //
        //  - MySQL will not drop an index a foreign key still needs
        //    ("Cannot drop index ...: needed in a foreign key constraint"),
        //    so the key and the column go together and the index is never
        //    named. `dropConstrainedForeignId` does exactly that.
        //  - SQLite has no such dependency but will not leave an index behind
        //    pointing at a column that no longer exists
        //    ("error in index ... after drop column"), so the indexes have to
        //    go first, by name.
        //
        // Hence the branch. It is the same three objects either way.
        $sqlite = Schema::getConnection()->getDriverName() === 'sqlite';

        Schema::table('intake_party_supervisors', function (Blueprint $table) use ($sqlite): void {
            if ($sqlite) {
                $table->dropUnique('intake_supervisors_user_unique');
            }
            $table->dropConstrainedForeignId('user_id');
        });

        Schema::table('intake_senders', function (Blueprint $table) use ($sqlite): void {
            if ($sqlite) {
                $table->dropIndex('intake_senders_entity_index');
                $table->dropUnique('intake_senders_user_unique');
            }
            $table->dropConstrainedForeignId('entity_id');
            $table->dropConstrainedForeignId('user_id');
        });
    }
};
