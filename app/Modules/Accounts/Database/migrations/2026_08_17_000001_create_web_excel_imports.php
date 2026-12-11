<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One workbook upload, from the moment it lands to the moment it is applied.
 *
 * ## Why the session is durable and the workbook is not
 *
 * The uploaded file is input. It is parsed once, normalized into an artifact on
 * the private disk, and deleted — a spreadsheet holding the whole estate's
 * customer data has no business sitting on the server after the rows it carried
 * have been read out of it. What survives is this row and the artifact: the
 * counts the operator was shown, the seal binding their confirmation to exactly
 * those rows, and the progress of the Apply.
 *
 * ## Why the counters are columns and not a JSON blob
 *
 * They are written from inside each batch transaction, so a worker that dies
 * between batches leaves an accurate `completed_batches` rather than a summary
 * it never got to rewrite. That number is the checkpoint a redelivered job
 * resumes from, which is what stops a retry writing the same accounts twice —
 * so it has to be a column the database updates atomically, not a field in a
 * document somebody re-serialises.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('web_excel_imports', function (Blueprint $table): void {
            $table->id();

            /*
             * The opaque handle the browser uses. Server-generated hex, never
             * anything the client chose, and validated as hex before it is
             * concatenated into an artifact path — the same discipline the Smart
             * Import reference already follows, for the same reason.
             */
            $table->char('reference', 40)->unique();

            $table->foreignId('actor_user_id')->constrained('users')->cascadeOnDelete();

            // For the screen only. Never used to build a path.
            $table->string('original_filename', 255);
            $table->unsignedBigInteger('file_bytes');

            // SHA-256 of the uploaded bytes. Binds the session to one file, so a
            // second upload cannot inherit the first one's confirmation.
            $table->char('workbook_hash', 64);

            $table->string('status', 24)->index();

            /*
             * The two seals.
             *
             * `manifest_hash` covers the normalized rows read out of the file;
             * `preview_hash` covers the plan the operator actually saw — the
             * per-row action, payload and observed account state. Confirmation
             * quotes the second one back, so a preview regenerated behind the
             * screen cannot be applied as though it were the one reviewed.
             */
            $table->char('manifest_hash', 64)->nullable();
            $table->char('preview_hash', 64)->nullable();

            $table->unsignedInteger('workbook_row_count')->default(0);
            $table->unsignedInteger('unique_account_count')->default(0);

            // Reconciliation counts plus a bounded database-only sample. Never
            // the full estate list: this column is read on every poll.
            $table->json('reconciliation')->nullable();
            $table->json('preview_counts')->nullable();

            $table->unsignedInteger('total_batches')->default(0);
            $table->unsignedInteger('completed_batches')->default(0);
            $table->unsignedInteger('processed_rows')->default(0);
            $table->unsignedInteger('created_count')->default(0);
            $table->unsignedInteger('updated_count')->default(0);
            $table->unsignedInteger('unchanged_count')->default(0);
            $table->unsignedInteger('blocked_count')->default(0);

            // Machine code, Arabic message, and which batch stopped. Never a
            // stack trace and never a row's values.
            $table->json('failure')->nullable();

            $table->timestamp('expires_at')->index();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->timestamps();

            // The two questions asked on every poll and every cleanup run.
            $table->index(['actor_user_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('web_excel_imports');
    }
};
