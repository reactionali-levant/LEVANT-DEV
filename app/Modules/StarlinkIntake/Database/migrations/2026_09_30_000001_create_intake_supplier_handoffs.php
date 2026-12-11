<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * «إحالة للمورد» — an Operator hands an existing request to the supplier for
 * one question (the account owes a payment, or another stated reason), and the
 * supplier answers yes or no.
 *
 * A handoff is its own record, never a status of the request: the request stays
 * `pending`, its `command` and `approval_status` are untouched, and nothing
 * here can complete it. While a handoff is ACTIVE the request is nobody's to
 * act on but the supplier's — `IntakeSubmission::isOperatorActionable()` asks
 * this table — and when the supplier answers, it is the Operator's again.
 *
 * ## One active handoff per request, in the schema
 *
 * `active_slot` is 1 while the handoff waits and NULL once decided, under
 * `UNIQUE (submission_id, active_slot)` — the same device the activation jobs
 * use. Two Operators pressing at once cannot both win: the second insert
 * violates the index. NULLs do not collide, so the history is unlimited.
 *
 * ## The supplier's buttons
 *
 * One random token per handoff, stored as its SHA-256 (`action_token_hash`,
 * unique). The buttons carry it; a decided handoff refuses it; a newer handoff
 * has another token, so an old message can never decide a newer question.
 *
 * ## A «no» needs the supplier's words
 *
 * The note is collected in a private chat. `note_prompt_open` is 1 while one
 * supplier is writing it, under `UNIQUE (note_prompt_chat_id,
 * note_prompt_open)`: one open note per supplier chat, so a typed line can
 * only ever answer one handoff.
 *
 * ## Ended by an answer, or withdrawn
 *
 * `resolved` and `unresolved` are the supplier's answers. `cancelled` is the
 * request's own Operator WITHDRAWING the question — a card that could never be
 * delivered must not hold a request forever. Withdrawal ends the sub-task
 * only: the request is untouched and actionable again. `decided_by_user_id`
 * and `decided_at` are who ended the handoff and when — the supplier who
 * answered, or the Operator who withdrew; `status` says which — and a
 * withdrawal also replaces the token hash, so no old button can act.
 *
 * ## Deliveries
 *
 * `intake_supplier_handoff_deliveries` holds the three Telegram messages a
 * handoff owes — the supplier's card, and after the answer the Operator's and
 * (for a «yes» only) the requester's notice — as durable rows, planned in the
 * transaction that makes them owed, sent after commit, and retried by
 * `intake:supplier-handoffs-recover`: `pending` → `sending` → `sent` |
 * `failed` | `uncertain` (never re-sent) | `superseded` (no longer owed).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('intake_supplier_handoffs', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('submission_id');
            $table->foreign('submission_id', 'intake_handoff_submission_fk')
                ->references('id')->on('intake_submissions')->cascadeOnDelete();
            // The request's command revision when it was handed off.
            $table->unsignedInteger('command_revision');
            $table->string('reason_code', 32);
            $table->text('reason_text')->nullable();
            $table->string('status', 16)->default('active');
            $table->unsignedTinyInteger('active_slot')->nullable()->default(1);
            $table->unsignedBigInteger('requested_by_user_id')->nullable();
            $table->foreign('requested_by_user_id', 'intake_handoff_requested_user_fk')
                ->references('id')->on('users')->nullOnDelete();
            $table->unsignedBigInteger('requested_by_operator_id')->nullable();
            $table->foreign('requested_by_operator_id', 'intake_handoff_requested_operator_fk')
                ->references('id')->on('intake_operators')->nullOnDelete();
            $table->char('action_token_hash', 64);
            // Who ended it: the supplier who answered, or the Operator who
            // withdrew it — `status` says which.
            $table->unsignedBigInteger('decided_by_user_id')->nullable();
            $table->foreign('decided_by_user_id', 'intake_handoff_decided_user_fk')
                ->references('id')->on('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->text('outcome_note')->nullable();
            $table->unsignedBigInteger('note_prompt_user_id')->nullable();
            $table->foreign('note_prompt_user_id', 'intake_handoff_prompt_user_fk')
                ->references('id')->on('users')->nullOnDelete();
            $table->string('note_prompt_chat_id', 32)->nullable();
            $table->unsignedTinyInteger('note_prompt_open')->nullable();
            $table->string('note_prompt_state', 16)->nullable();
            $table->timestamp('note_prompt_expires_at')->nullable();
            $table->timestamps();

            $table->unique(['submission_id', 'active_slot'], 'intake_handoff_one_active');
            $table->unique('action_token_hash', 'intake_handoff_token_unique');
            $table->unique(['note_prompt_chat_id', 'note_prompt_open'], 'intake_handoff_one_open_note');
            $table->index(['status', 'created_at'], 'intake_handoff_status_index');
        });

        Schema::create('intake_supplier_handoff_deliveries', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('handoff_id');
            $table->foreign('handoff_id', 'intake_handoff_delivery_handoff_fk')
                ->references('id')->on('intake_supplier_handoffs')->cascadeOnDelete();
            $table->string('recipient', 16);
            $table->unsignedBigInteger('operator_id')->nullable();
            $table->foreign('operator_id', 'intake_handoff_delivery_operator_fk')
                ->references('id')->on('intake_operators')->nullOnDelete();
            $table->string('status', 16)->default('pending');
            $table->unsignedInteger('attempt_count')->default(0);
            $table->timestamp('last_attempt_at')->nullable();
            $table->string('telegram_chat_id', 32)->nullable();
            $table->bigInteger('telegram_topic_id')->nullable();
            $table->unsignedBigInteger('telegram_message_id')->nullable();
            $table->string('error_code', 64)->nullable();
            $table->timestamps();

            $table->unique(['handoff_id', 'recipient'], 'intake_handoff_delivery_unique');
            $table->index(['status', 'last_attempt_at'], 'intake_handoff_delivery_retry_index');
        });

        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE intake_supplier_handoffs ADD CONSTRAINT intake_handoff_status_chk CHECK (status IN ('active','resolved','unresolved','cancelled'))");
            DB::statement("ALTER TABLE intake_supplier_handoffs ADD CONSTRAINT intake_handoff_reason_chk CHECK (reason_code IN ('payment_due','other'))");
            // Active holds the slot; a decided handoff never does.
            DB::statement("ALTER TABLE intake_supplier_handoffs ADD CONSTRAINT intake_handoff_slot_chk CHECK ((status = 'active' AND active_slot = 1) OR (status <> 'active' AND active_slot IS NULL))");
            DB::statement("ALTER TABLE intake_supplier_handoff_deliveries ADD CONSTRAINT intake_handoff_delivery_status_chk CHECK (status IN ('pending','sending','sent','failed','uncertain','superseded'))");
            DB::statement("ALTER TABLE intake_supplier_handoff_deliveries ADD CONSTRAINT intake_handoff_delivery_recipient_chk CHECK (recipient IN ('supplier','operator','requester'))");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('intake_supplier_handoff_deliveries');
        Schema::dropIfExists('intake_supplier_handoffs');
    }
};
