<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Every «📌 حجز الطلب» card the bot put on an Operator's phone (2026-10-22).
 *
 * When several Operators serve a request's Classification it is filed with no
 * owner and offered to each of them; the first to claim it owns it. The other
 * Operators' cards must not stay on their phones carrying the request after
 * that — so each card is recorded here, with the chat and message it was drawn
 * on, and retired once somebody claims: deleted, or edited into a one-line
 * tombstone with no details and no buttons when Telegram will not delete it.
 *
 * Durable rather than remembered by a process: a claim made after a restart,
 * or on the web, still finds every card it has to retire. Authorization never
 * reads this table — a stale button is refused by the claim itself.
 *
 * `state`: `open` (on screen, claimable), `claimed` (the claimant's own card,
 * now their working card), `retired` (deleted or tombstoned), `retire_failed`
 * (neither worked; the button is still inert server-side).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('intake_request_offers', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('submission_id')->constrained('intake_submissions')->cascadeOnDelete();
            $table->foreignId('operator_id')->nullable()->constrained('intake_operators')->nullOnDelete();
            $table->string('telegram_chat_id', 32);
            $table->unsignedBigInteger('telegram_message_id')->nullable();
            $table->string('state', 16)->default('open');
            $table->timestamp('retired_at')->nullable();
            $table->timestamps();

            $table->index(['submission_id', 'state'], 'intake_request_offers_submission_state_index');
            // The card a press came from, found by the message it was drawn on.
            $table->index(['telegram_chat_id', 'telegram_message_id'], 'intake_request_offers_message_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('intake_request_offers');
    }
};
