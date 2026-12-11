<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What the operator has typed into the completion card so far.
 *
 * Pressing "تم الإيقاف" on a stop, temporary stop or reactivation no longer
 * finalises the request; it opens a card offering a financial status and an
 * internal account note, both optional, and finishes on إنهاء. That exchange
 * spans several callbacks and two free-text replies, so it needs somewhere to
 * live between them.
 *
 * ## Its own table rather than the conversation bag
 *
 * `intake_conversations.collected` is the requester's answers — it is handed to
 * the submission service and becomes the request. Completion values are the
 * operator's, they belong to a different actor at a different stage, and mixing
 * them into that bag would mean remembering to strip them at every submission
 * path. The conversation still routes the free text; only the values live here.
 *
 * ## One draft per request
 *
 * Unique on `submission_id`. Pressing the original "تم الإيقاف" button a second
 * time reopens the card the operator was already filling in rather than
 * starting a blank one — losing half-typed values to a double-press is exactly
 * the kind of small betrayal that stops people trusting the tool.
 *
 * The row is deleted when the request finalises: it is scaffolding for one
 * exchange, not a record of it. What was entered lives on the account and in
 * the audit trail afterwards.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('intake_completion_drafts', function (Blueprint $table): void {
            $table->id();

            $table->foreignId('submission_id')
                ->constrained('intake_submissions', indexName: 'intake_completion_draft_submission_fk')
                ->cascadeOnDelete();

            // Who opened it. The finaliser re-checks authority from scratch, so
            // this is for attribution and for refusing a card somebody else is
            // holding — never a substitute for the authorisation check.
            $table->string('operator_telegram_id', 32);

            // Both optional, and NULL is meaningful: it is what "the operator
            // skipped this" looks like, and it is why finalisation can tell a
            // skipped field from one deliberately set to something.
            $table->text('financial_status')->nullable();
            $table->text('account_note')->nullable();

            // The message the card is drawn on, so every later state edits it
            // instead of posting another.
            $table->unsignedBigInteger('card_message_id')->nullable();

            $table->timestamps();

            $table->unique('submission_id', 'intake_completion_draft_submission_unique');
        });
    }

    public function down(): void
    {
        // Safe. The table holds a half-finished card and nothing else; a
        // request whose card is dropped is simply back to needing its
        // completion pressed again, and every completed one has already
        // written what it had to the account.
        Schema::dropIfExists('intake_completion_drafts');
    }
};
