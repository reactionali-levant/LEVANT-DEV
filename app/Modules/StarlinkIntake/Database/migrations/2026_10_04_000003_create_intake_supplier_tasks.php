<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * «طلبات المورد» — work an Operator asks the supplier to do on an account,
 * with no customer request behind it: «💳 طلب دفع» (pay the account) and
 * «💳 إضافة بطاقة للحساب» (put a payment card on it).
 *
 * Deliberately NOT an intake request type and not an `intake_submissions`
 * row: nobody files it from the requester's menus, no Supervisor approves it,
 * no requester is ever told about it, and it moves nothing on the account or
 * on any request. It is the task and its outcome, and nothing else — in
 * particular never a card number: LEVANT does not collect or carry one.
 *
 * ## One open task per account and type
 *
 * `open_slot` is 1 while the task waits for the supplier and NULL once
 * answered, under `UNIQUE (starlink_account_id, type, open_slot)` — the device
 * the handoffs and activation jobs use. A double-submitted confirmation, or
 * two Operators asking at once, cannot put two identical cards in front of
 * the supplier. NULLs do not collide, so the history is unlimited.
 *
 * ## The supplier's buttons, and their «❌» note
 *
 * Exactly the handoff's shape: one random token per send, stored as its
 * SHA-256 (`action_token_hash`, unique), so a card's buttons decide only that
 * task and only while it is open; a «❌» needs the supplier's reason, written
 * in a private chat, one open note per chat (`UNIQUE (note_prompt_chat_id,
 * note_prompt_open)`) — and the services refuse to open one while the same
 * chat has a handoff note, an activation failure reason or an Operator prompt
 * open, so a typed line answers exactly one question.
 *
 * ## Deliveries
 *
 * `intake_supplier_task_deliveries` holds the two Telegram messages a task
 * owes — the supplier's card, then the requesting Operator's notice of the
 * answer — as durable rows, planned in the transaction that makes them owed,
 * claimed under the task's lock, sent after commit and retried by
 * `intake:supplier-tasks-recover`: `pending` → `sending` → `sent` | `failed`
 * | `uncertain` (never re-sent) | `superseded` (no longer owed). There is no
 * requester recipient, and the CHECK says so.
 *
 * ## MySQL CHECKs spell NULL out
 *
 * A CHECK whose expression evaluates to NULL passes, so `open_slot = 1` alone
 * would let an open task in with no slot. Every comparison against a
 * nullable column is paired with an explicit `IS NULL` / `IS NOT NULL`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('intake_supplier_tasks', function (Blueprint $table): void {
            $table->id();
            $table->string('public_id', 26)->unique('intake_supplier_task_public_id_unique');
            $table->string('type', 16);
            $table->unsignedBigInteger('starlink_account_id')->nullable();
            $table->foreign('starlink_account_id', 'intake_supplier_task_account_fk')
                ->references('id')->on('starlink_accounts')->nullOnDelete();
            // Snapshots: what the supplier was asked about, whatever later
            // happens to the account row.
            $table->string('account_number', 32);
            $table->unsignedBigInteger('classification_id')->nullable();
            $table->foreign('classification_id', 'intake_supplier_task_classification_fk')
                ->references('id')->on('classifications')->nullOnDelete();
            $table->text('note')->nullable();
            $table->string('status', 16)->default('open');
            $table->unsignedTinyInteger('open_slot')->nullable();
            $table->string('channel', 16);
            $table->unsignedBigInteger('requested_by_user_id')->nullable();
            $table->foreign('requested_by_user_id', 'intake_supplier_task_requested_by_fk')
                ->references('id')->on('users')->nullOnDelete();
            $table->unsignedBigInteger('requested_by_operator_id')->nullable();
            $table->foreign('requested_by_operator_id', 'intake_supplier_task_operator_fk')
                ->references('id')->on('intake_operators')->nullOnDelete();
            $table->string('action_token_hash', 64)->unique('intake_supplier_task_token_unique');
            $table->unsignedBigInteger('decided_by_user_id')->nullable();
            $table->foreign('decided_by_user_id', 'intake_supplier_task_decided_by_fk')
                ->references('id')->on('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->text('outcome_note')->nullable();
            $table->unsignedBigInteger('note_prompt_user_id')->nullable();
            $table->string('note_prompt_chat_id', 32)->nullable();
            $table->unsignedTinyInteger('note_prompt_open')->nullable();
            $table->string('note_prompt_state', 16)->nullable();
            $table->timestamp('note_prompt_expires_at')->nullable();
            $table->timestamps();

            $table->unique(['starlink_account_id', 'type', 'open_slot'], 'intake_supplier_task_one_open');
            $table->unique(['note_prompt_chat_id', 'note_prompt_open'], 'intake_supplier_task_one_open_note');
            $table->index(['classification_id', 'created_at'], 'intake_supplier_task_scope_index');
            $table->index(['status', 'created_at'], 'intake_supplier_task_status_index');
        });

        Schema::create('intake_supplier_task_deliveries', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('task_id');
            $table->foreign('task_id', 'intake_supplier_task_delivery_task_fk')
                ->references('id')->on('intake_supplier_tasks')->cascadeOnDelete();
            $table->string('recipient', 16);
            $table->unsignedBigInteger('operator_id')->nullable();
            $table->foreign('operator_id', 'intake_supplier_task_delivery_operator_fk')
                ->references('id')->on('intake_operators')->nullOnDelete();
            $table->string('status', 16)->default('pending');
            $table->unsignedInteger('attempt_count')->default(0);
            $table->timestamp('last_attempt_at')->nullable();
            $table->string('telegram_chat_id', 32)->nullable();
            $table->bigInteger('telegram_topic_id')->nullable();
            $table->unsignedBigInteger('telegram_message_id')->nullable();
            $table->string('error_code', 64)->nullable();
            $table->timestamps();

            $table->unique(['task_id', 'recipient'], 'intake_supplier_task_delivery_unique');
            $table->index(['status', 'last_attempt_at'], 'intake_supplier_task_delivery_retry_index');
        });

        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE intake_supplier_tasks ADD CONSTRAINT intake_supplier_task_type_chk CHECK (type IN ('payment','add_card'))");
            DB::statement("ALTER TABLE intake_supplier_tasks ADD CONSTRAINT intake_supplier_task_status_chk CHECK (status IN ('open','done','not_done','cancelled'))");
            DB::statement("ALTER TABLE intake_supplier_tasks ADD CONSTRAINT intake_supplier_task_slot_chk CHECK ((status = 'open' AND open_slot IS NOT NULL AND open_slot = 1) OR (status <> 'open' AND open_slot IS NULL))");
            DB::statement("ALTER TABLE intake_supplier_tasks ADD CONSTRAINT intake_supplier_task_decided_chk CHECK ((status = 'open' AND decided_at IS NULL) OR (status <> 'open' AND decided_at IS NOT NULL))");
            DB::statement("ALTER TABLE intake_supplier_tasks ADD CONSTRAINT intake_supplier_task_reason_chk CHECK (status <> 'not_done' OR (outcome_note IS NOT NULL AND outcome_note <> ''))");
            DB::statement("ALTER TABLE intake_supplier_tasks ADD CONSTRAINT intake_supplier_task_note_slot_chk CHECK (note_prompt_open IS NULL OR (note_prompt_open = 1 AND status = 'open' AND note_prompt_chat_id IS NOT NULL))");
            DB::statement("ALTER TABLE intake_supplier_task_deliveries ADD CONSTRAINT intake_supplier_task_delivery_status_chk CHECK (status IN ('pending','sending','sent','failed','uncertain','superseded'))");
            DB::statement("ALTER TABLE intake_supplier_task_deliveries ADD CONSTRAINT intake_supplier_task_delivery_recipient_chk CHECK (recipient IN ('supplier','operator'))");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('intake_supplier_task_deliveries');
        Schema::dropIfExists('intake_supplier_tasks');
    }
};
