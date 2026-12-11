<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Near-due reminders for an open «إيقاف» / «إيقاف مؤقت» request.
 *
 * A stop filed close to the device's payment due date has to be done before
 * that date, or the line is billed for another month. When the request
 * becomes a stop — filed, or converted into one from another type and
 * approved — the account's `payment_due_date` is compared with that business
 * day on the application calendar; 0–3 days ahead, inclusive, arms a
 * reminder. The Operator responsible is then warned with the request card and
 * reminded every six hours until the request is closed.
 *
 * ## Request lifecycle state, never account state
 *
 * One row per stop obligation, naming the request revision and type it
 * currently answers for (`UNIQUE submission_id, command_revision`). An
 * approved conversion between the two stop types, and a rejected conversion,
 * move the row in place onto the request's new revision — snapshot and
 * progress kept; a conversion out of a stop ends it; and a row left on a
 * revision the request has moved off acts on nothing. Nothing here is written
 * to `starlink_accounts`, and no account row is locked for the reminder's
 * lifetime.
 *
 * ## The due date is a snapshot
 *
 * `payment_due_date`, `qualified_on` and `days_until_due` are what the rule
 * compared, kept as they were. The account's own date rolls into the next
 * month on the 1st (`accounts:refresh-current-due-dates`); a request that
 * qualified against the 20th of October keeps reminding about the 20th of
 * October until it is closed.
 *
 * ## Delivery
 *
 * `next_reminder_at` is when the next warning is owed (null: as soon as the
 * request is Operator work). A send is CLAIMED under the request's row lock —
 * `claimed_at` / `claim_cycle` — and one row per recipient of that cycle is
 * written to `intake_stop_due_reminder_deliveries`, unique per cycle and chat,
 * so two workers, a manual run and the approval's immediate send cannot put
 * one interval on a phone twice. A confirmed send moves `next_reminder_at` six
 * hours on; a definite failure retries on a backoff; an uncertain one is never
 * re-sent within its interval. `ended_at` / `ended_reason` close the row when
 * the request does.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('intake_stop_due_reminders', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('submission_id');
            $table->foreign('submission_id', 'isdr_submission_fk')
                ->references('id')->on('intake_submissions')->cascadeOnDelete();
            $table->unsignedInteger('command_revision');
            $table->string('command', 32);
            $table->unsignedBigInteger('starlink_account_id')->nullable();
            $table->foreign('starlink_account_id', 'isdr_account_fk')
                ->references('id')->on('starlink_accounts')->nullOnDelete();
            // The number as it was: the business key, kept if the row ever goes.
            $table->string('account_number', 32);
            $table->date('payment_due_date');
            $table->date('qualified_on');
            $table->unsignedTinyInteger('days_until_due');
            $table->string('business_timezone', 64);
            $table->string('status', 16)->default('active');
            $table->string('ended_reason', 32)->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->timestamp('next_reminder_at')->nullable();
            $table->timestamp('claimed_at')->nullable();
            $table->unsignedInteger('claim_cycle')->nullable();
            $table->unsignedInteger('cycle')->default(0);
            $table->unsignedInteger('delivered_count')->default(0);
            $table->unsignedInteger('consecutive_failures')->default(0);
            $table->timestamp('first_sent_at')->nullable();
            $table->timestamp('last_sent_at')->nullable();
            $table->timestamp('unreachable_since')->nullable();
            $table->timestamps();

            $table->unique(['submission_id', 'command_revision'], 'isdr_one_per_revision');
            $table->index(['status', 'next_reminder_at'], 'isdr_due_index');
        });

        Schema::create('intake_stop_due_reminder_deliveries', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('reminder_id');
            $table->foreign('reminder_id', 'isdr_delivery_reminder_fk')
                ->references('id')->on('intake_stop_due_reminders')->cascadeOnDelete();
            $table->unsignedInteger('cycle');
            $table->unsignedBigInteger('operator_id')->nullable();
            $table->foreign('operator_id', 'isdr_delivery_operator_fk')
                ->references('id')->on('intake_operators')->nullOnDelete();
            $table->string('telegram_chat_id', 32);
            $table->string('status', 16);
            $table->timestamp('attempted_at');
            $table->unsignedBigInteger('telegram_message_id')->nullable();
            $table->string('error_code', 64)->nullable();
            $table->timestamps();

            $table->unique(['reminder_id', 'cycle', 'telegram_chat_id'], 'isdr_delivery_once_per_chat');
            $table->index(['reminder_id', 'status'], 'isdr_delivery_status_index');
        });

        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE intake_stop_due_reminders ADD CONSTRAINT isdr_status_chk CHECK (status IN ('active','ended'))");
            DB::statement("ALTER TABLE intake_stop_due_reminders ADD CONSTRAINT isdr_command_chk CHECK (command IN ('device_stop','device_temporary_stop'))");
            // An ended reminder says when and why; an active one has not ended.
            DB::statement("ALTER TABLE intake_stop_due_reminders ADD CONSTRAINT isdr_end_chk CHECK ((status = 'active' AND ended_at IS NULL AND ended_reason IS NULL) OR (status = 'ended' AND ended_at IS NOT NULL AND ended_reason IS NOT NULL))");
            // Qualifying is the only reason a row exists: due 0–3 days after the business day.
            DB::statement('ALTER TABLE intake_stop_due_reminders ADD CONSTRAINT isdr_window_chk CHECK (days_until_due <= 3 AND payment_due_date >= qualified_on)');
            DB::statement("ALTER TABLE intake_stop_due_reminder_deliveries ADD CONSTRAINT isdr_delivery_status_chk CHECK (status IN ('sending','sent','failed','uncertain'))");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('intake_stop_due_reminder_deliveries');
        Schema::dropIfExists('intake_stop_due_reminders');
    }
};
