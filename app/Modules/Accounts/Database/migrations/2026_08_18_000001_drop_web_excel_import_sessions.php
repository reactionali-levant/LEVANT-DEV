<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * Remove the second importer's session table, now that there is one importer.
 *
 * `web_excel_imports` held nothing but the state of a review in progress: the
 * uploaded file's key, its hash, a reconciliation snapshot, a preview seal and a
 * batch counter. Every one of those is a description of a session, and every
 * session it could describe is over — the endpoints, the jobs, the page and the
 * cleanup command are all gone. A table nothing reads and nothing writes is not
 * kept "just in case"; it is a thing the next person has to work out.
 *
 * ## What is deliberately NOT dropped
 *
 * `excel_account_sync_operations` and `excel_account_sync_batches` stay, and
 * that is a decision rather than an oversight. They are not session state: they
 * record operations that were actually applied to production accounts through
 * the retired desktop path, keyed by the operation uuid that made each write
 * idempotent. `audit_events` covers the same ground, but a second, narrower
 * record of "which sheet operation changed this account" costs two empty tables
 * and answers a question nothing else answers as directly. Dropping business
 * history to tidy a schema is the wrong trade.
 *
 * ## The artifacts on disk
 *
 * The rows are the index into `web-excel/<reference>.upload` and
 * `.rows.jsonl` on the private `account_imports` disk. Dropping the table
 * without removing those would leave files nothing can name — so the directory
 * goes with it, and only that directory: Smart Import's own artifacts live under
 * `previews/` and are untouched.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Guarded, because a fresh environment may never have had the table.
        if (Storage::disk('account_imports')->exists('web-excel')) {
            Storage::disk('account_imports')->deleteDirectory('web-excel');
        }

        Schema::dropIfExists('web_excel_imports');
    }

    /**
     * Recreates the table, empty.
     *
     * A rollback restores the shape, not the sessions — the uploads they pointed
     * at are gone, and a review cannot be resumed from a row alone. That is the
     * honest reversal: the column definitions are copied from the creating
     * migration so a `migrate:rollback` leaves a schema the old code would
     * recognise, and nothing pretends the data came back.
     */
    public function down(): void
    {
        if (Schema::hasTable('web_excel_imports')) {
            return;
        }

        Schema::create('web_excel_imports', function (Blueprint $table): void {
            $table->id();
            $table->char('reference', 40)->unique();
            $table->foreignId('actor_user_id')->constrained('users')->cascadeOnDelete();
            $table->string('original_filename', 190);
            $table->string('status', 24)->default('uploaded')->index();
            $table->string('failure_code', 64)->nullable();
            $table->char('workbook_hash', 64)->nullable();
            $table->char('preview_hash', 64)->nullable();
            $table->json('reconciliation')->nullable();
            $table->json('preview_counts')->nullable();
            $table->json('result')->nullable();
            $table->unsignedInteger('total_batches')->default(0);
            $table->unsignedInteger('completed_batches')->default(0);
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamp('expires_at')->nullable()->index();
            $table->timestamps();
        });
    }
};
