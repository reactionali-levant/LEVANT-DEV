<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The invoice images for one day's payment work.
 *
 * ## Keyed by a DATE, not a billing day and not an account
 *
 * The supplier works a whole mailbox family in a sitting — `bg-18`, `bg-18-01`
 * and `bg-18-02` are all billing day 18 — and keeps the invoice screenshots for
 * that sitting. One set of images covers the seventy-odd accounts they paid, so
 * attaching them to a ledger row would store the same file dozens of times and
 * make "which invoice covers this account" unanswerable.
 *
 * The identity is the exact date (`2026-09-18`), never the bare day. "Day 18"
 * repeats every month and would silently merge September's evidence with
 * October's. `billing_day` is stored beside it as the family the date belongs
 * to — derived server-side from the uploader's authorised mailbox, never sent
 * by a client — because it is what an upload is authorised against.
 *
 * The date is the same one the ledger already carries: `due_date`. That is what
 * lets the workspace put a day's images next to that day's money without a
 * second join key that could drift.
 *
 * ## Append-oriented, like the ledger beside it
 *
 * A row is never edited and never deleted. Withdrawing an image — the wrong
 * screenshot, something that should not have left the supplier's phone —
 * removes the BYTES and keeps the row, so who uploaded what, when, and with
 * which digest survives the removal. `withdrawn_at` is the only column an
 * existing row ever gains.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('provider_invoice_evidence', function (Blueprint $table): void {
            $table->id();

            // The client-facing handle, as everywhere else in this feature: a
            // ULID, so a download URL neither counts the estate's images nor
            // lets one be guessed.
            $table->char('public_id', 26)->unique();

            /*
             * The day's identity, and the ledger's own `due_date`.
             *
             * A date rather than a timestamp: the evidence belongs to a billing
             * day, and storing the upload's clock time here would make two
             * uploads on either side of midnight look like different days.
             * `uploaded_at` below is where the clock lives.
             */
            $table->date('evidence_date');

            // The mailbox family the date belongs to (18 for bg.18 / bg.18.01).
            // Derived from the uploader's authorised mailbox; a client never
            // sends it.
            $table->unsignedTinyInteger('billing_day');

            /*
             * Where the bytes are, on the private disk, under a name this
             * server generated.
             *
             * Never a path a client chose or influenced. The original filename
             * is kept separately, sanitised, for the humans reading a download.
             */
            $table->string('disk_path', 255);
            $table->string('original_name', 255);
            $table->string('mime', 64);
            $table->unsignedInteger('bytes');

            /*
             * The content digest, and the deduplication key.
             *
             * A supplier who double-taps the upload button sends the same bytes
             * twice; UNIQUE (evidence_date, sha256) makes the second one a
             * no-op instead of a second copy, deterministically and at the
             * database rather than by a check the second request could race.
             */
            $table->char('sha256', 64);

            $table->foreignId('uploaded_by_user_id')->nullable()
                ->constrained('users')->nullOnDelete();
            $table->timestamp('uploaded_at');

            // The withdrawal record. The row survives; only the bytes go.
            $table->timestamp('withdrawn_at')->nullable();
            $table->foreignId('withdrawn_by_user_id')->nullable()
                ->constrained('users')->nullOnDelete();
            $table->string('withdrawal_reason', 500)->nullable();

            $table->timestamps();

            $table->unique(['evidence_date', 'sha256'], 'provider_invoice_evidence_dedup_unique');
            $table->index(['evidence_date', 'withdrawn_at'], 'provider_invoice_evidence_date_idx');
            $table->index(['billing_day', 'evidence_date'], 'provider_invoice_evidence_day_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('provider_invoice_evidence');
    }
};
