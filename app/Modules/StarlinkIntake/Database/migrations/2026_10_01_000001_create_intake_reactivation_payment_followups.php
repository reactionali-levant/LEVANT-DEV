<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * «مطلوب دفع بعد إعادة تفعيل» — a payment the supplier owes Starlink because a
 * line was reactivated AFTER its payment date had passed.
 *
 * The supplier pays each account around its `payment_due_date`. A device
 * reactivated on the 23rd of a cycle due on the 20th is never looked at again
 * that month, and stops again for the payment nobody made. This table is the
 * durable record that the payment is owed: created from proof that Starlink
 * reactivated the line, never from a customer request, and never from a
 * Telegram message — the card is how the supplier hears of it, not where it
 * lives.
 *
 * ## One follow-up per piece of evidence, in the schema
 *
 * `starlink_operation_event_id` is the reactivation evidence — a LEVANT
 * reactivation in «سجل عمليات Starlink», or a sync's observation of one made
 * outside LEVANT — and it is UNIQUE. A retried event, a re-run sync and two
 * workers at once all meet this index; only one row can exist for it. The
 * account is NOT the key: a line reactivated again in a later operation owes
 * again.
 *
 * ## Who did it
 *
 * `evidence` is `performed` for a reactivation LEVANT recorded with its
 * performer, `observed` for one a sync found that nobody in LEVANT did — the
 * same performer/observer split the operation log keeps. `confirmation` says
 * what proved it landed: the Extension's own read-back, a later sync of the
 * same operation, or a sync that observed the line come back.
 *
 * ## What was decided, and on what
 *
 * `payment_due_date` and `reactivated_on` are the two calendar dates the rule
 * compared (strictly before: a reactivation ON the due date is still inside the
 * supplier's normal run), on `business_timezone`. `submission_id` is the
 * customer request it served, when exactly one can be named; `origin` says
 * whether one was, none was, or several were and none was chosen.
 *
 * ## The supplier's button
 *
 * One random token per sent card, stored only as SHA-256 (`action_token_hash`,
 * unique) and replaced on every send, so a card drawn earlier acts on nothing.
 *
 * ## Deliveries
 *
 * `intake_reactivation_payment_followup_deliveries`: the supplier's card, and
 * after completion the owning Operator's notice, as durable rows planned in
 * the transaction that owes them, sent after commit and retried by
 * `intake:reactivation-payments-recover` — `pending` → `sending` → `sent` |
 * `failed` | `uncertain` (never re-sent) | `superseded` (no longer owed).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('intake_reactivation_payment_followups', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('starlink_account_id')->nullable();
            $table->foreign('starlink_account_id', 'rpf_account_fk')
                ->references('id')->on('starlink_accounts')->nullOnDelete();
            // The number as it was: the business key, kept if the row ever goes.
            $table->string('account_number', 32);
            $table->unsignedBigInteger('starlink_operation_event_id');
            $table->foreign('starlink_operation_event_id', 'rpf_evidence_fk')
                ->references('id')->on('starlink_operation_events')->restrictOnDelete();
            $table->string('evidence', 16);
            $table->string('confirmation', 24);
            $table->unsignedBigInteger('confirming_event_id')->nullable();
            $table->foreign('confirming_event_id', 'rpf_confirming_event_fk')
                ->references('id')->on('starlink_operation_events')->restrictOnDelete();
            $table->string('confirming_sync_operation_id', 64)->nullable();
            $table->unsignedBigInteger('performed_by_user_id')->nullable();
            $table->foreign('performed_by_user_id', 'rpf_performer_fk')
                ->references('id')->on('users')->nullOnDelete();
            $table->unsignedBigInteger('observed_by_user_id')->nullable();
            $table->foreign('observed_by_user_id', 'rpf_observer_fk')
                ->references('id')->on('users')->nullOnDelete();
            $table->timestamp('reactivated_at');
            $table->date('reactivated_on');
            $table->date('payment_due_date');
            $table->string('business_timezone', 64);
            $table->unsignedBigInteger('submission_id')->nullable();
            $table->foreign('submission_id', 'rpf_submission_fk')
                ->references('id')->on('intake_submissions')->nullOnDelete();
            $table->string('origin', 16);
            $table->string('status', 16)->default('open');
            $table->char('action_token_hash', 64);
            $table->timestamp('completed_at')->nullable();
            $table->unsignedBigInteger('completed_by_user_id')->nullable();
            $table->foreign('completed_by_user_id', 'rpf_completer_fk')
                ->references('id')->on('users')->nullOnDelete();
            $table->timestamps();

            $table->unique('starlink_operation_event_id', 'rpf_one_per_evidence');
            $table->unique('action_token_hash', 'rpf_token_unique');
            $table->index(['starlink_account_id', 'reactivated_at'], 'rpf_account_index');
            $table->index(['status', 'created_at'], 'rpf_status_index');
        });

        Schema::create('intake_reactivation_payment_followup_deliveries', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('followup_id');
            $table->foreign('followup_id', 'rpf_delivery_followup_fk')
                ->references('id')->on('intake_reactivation_payment_followups')->cascadeOnDelete();
            $table->string('recipient', 16);
            $table->unsignedBigInteger('operator_id')->nullable();
            $table->foreign('operator_id', 'rpf_delivery_operator_fk')
                ->references('id')->on('intake_operators')->nullOnDelete();
            $table->string('status', 16)->default('pending');
            $table->unsignedInteger('attempt_count')->default(0);
            $table->timestamp('last_attempt_at')->nullable();
            $table->string('telegram_chat_id', 32)->nullable();
            $table->bigInteger('telegram_topic_id')->nullable();
            $table->unsignedBigInteger('telegram_message_id')->nullable();
            $table->string('error_code', 64)->nullable();
            $table->timestamps();

            $table->unique(['followup_id', 'recipient'], 'rpf_delivery_unique');
            $table->index(['status', 'last_attempt_at'], 'rpf_delivery_retry_index');
        });

        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE intake_reactivation_payment_followups ADD CONSTRAINT rpf_status_chk CHECK (status IN ('open','completed'))");
            DB::statement("ALTER TABLE intake_reactivation_payment_followups ADD CONSTRAINT rpf_evidence_chk CHECK (evidence IN ('performed','observed'))");
            DB::statement("ALTER TABLE intake_reactivation_payment_followups ADD CONSTRAINT rpf_confirmation_chk CHECK (confirmation IN ('verified_read_back','provider_sync','provider_observation'))");
            DB::statement("ALTER TABLE intake_reactivation_payment_followups ADD CONSTRAINT rpf_origin_chk CHECK (origin IN ('linked','none','ambiguous'))");
            // A completed follow-up says when; an open one has not been.
            DB::statement("ALTER TABLE intake_reactivation_payment_followups ADD CONSTRAINT rpf_completion_chk CHECK ((status = 'open' AND completed_at IS NULL) OR (status = 'completed' AND completed_at IS NOT NULL))");
            // Overdue is the only reason a row exists: strictly before.
            DB::statement('ALTER TABLE intake_reactivation_payment_followups ADD CONSTRAINT rpf_overdue_chk CHECK (payment_due_date < reactivated_on)');
            DB::statement("ALTER TABLE intake_reactivation_payment_followup_deliveries ADD CONSTRAINT rpf_delivery_status_chk CHECK (status IN ('pending','sending','sent','failed','uncertain','superseded'))");
            DB::statement("ALTER TABLE intake_reactivation_payment_followup_deliveries ADD CONSTRAINT rpf_delivery_recipient_chk CHECK (recipient IN ('supplier','operator'))");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('intake_reactivation_payment_followup_deliveries');
        Schema::dropIfExists('intake_reactivation_payment_followups');
    }
};
