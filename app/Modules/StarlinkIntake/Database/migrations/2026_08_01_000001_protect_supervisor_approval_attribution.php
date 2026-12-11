<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Make the database refuse to forget who approved a request.
 *
 * `intake_submissions.approved_by_supervisor_id` and `rejected_by_supervisor_id`
 * were `ON DELETE SET NULL`. Deleting a supervisor row therefore did not fail —
 * it quietly rewrote history, turning "approved by مشرف #7" into "approved by
 * nobody" on every submission that named them. The record of who authorised an
 * activation is not a convenience field; losing it is the thing this schema
 * exists to prevent.
 *
 * Both become `ON DELETE RESTRICT`. A supervisor that has decided anything can
 * no longer be deleted at all, by any path — application, console, or somebody
 * at a database prompt at two in the morning. The application layer already
 * deactivates instead of deleting; this is the guard for when the application
 * layer is not what is running.
 *
 * The third change is the one that was easy to miss. `intake_party_supervisors.
 * intake_party_id` was `ON DELETE CASCADE`, and `intake_parties` rows are
 * deletable through the admin API. So deleting a deprecated party would
 * cascade-delete its supervisors, and *that* delete would then null the
 * approval columns — the attribution would be gone without anybody having
 * asked to remove a supervisor at all. The party column is deprecated,
 * nullable, and no longer the owner of anything; the classification is. It
 * becomes `ON DELETE SET NULL`, which is what a deprecated back-reference
 * should have been from the start.
 *
 * No column is added, dropped or renamed. No row is touched. Only three delete
 * rules change, and `down()` restores all three exactly.
 *
 * Both engines handle this, by different means: MySQL alters the constraint in
 * place, SQLite rebuilds the table. Verified up/down/up on both.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('intake_submissions', function (Blueprint $table): void {
            $table->dropForeign(['approved_by_supervisor_id']);
            $table->dropForeign(['rejected_by_supervisor_id']);

            $table->foreign('approved_by_supervisor_id')
                ->references('id')->on('intake_party_supervisors')->restrictOnDelete();
            $table->foreign('rejected_by_supervisor_id')
                ->references('id')->on('intake_party_supervisors')->restrictOnDelete();
        });

        Schema::table('intake_party_supervisors', function (Blueprint $table): void {
            $table->dropForeign(['intake_party_id']);
            $table->foreign('intake_party_id')
                ->references('id')->on('intake_parties')->nullOnDelete();
        });
    }

    public function down(): void
    {
        // Restores the previous rules exactly. Reversing this reopens the
        // history-erasing paths above, which is why it is a rollback step and
        // not an option.
        Schema::table('intake_party_supervisors', function (Blueprint $table): void {
            $table->dropForeign(['intake_party_id']);
            $table->foreign('intake_party_id')
                ->references('id')->on('intake_parties')->cascadeOnDelete();
        });

        Schema::table('intake_submissions', function (Blueprint $table): void {
            $table->dropForeign(['approved_by_supervisor_id']);
            $table->dropForeign(['rejected_by_supervisor_id']);

            $table->foreign('approved_by_supervisor_id')
                ->references('id')->on('intake_party_supervisors')->nullOnDelete();
            $table->foreign('rejected_by_supervisor_id')
                ->references('id')->on('intake_party_supervisors')->nullOnDelete();
        });
    }
};
