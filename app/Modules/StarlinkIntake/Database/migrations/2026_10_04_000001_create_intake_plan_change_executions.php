<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * «تغيير الباقة» on Starlink — LEVANT's grant to send ONE provider write for
 * one approved request, and what became of it.
 *
 * The Extension (0.10.4) guarded the write with a browser-local key: a read,
 * then a write, in each tab's own storage. Two tabs both read "no guard",
 * both passed their preflight and both sent the change — and another
 * profile, machine or Operator never saw the key at all. A provider write
 * that changes a customer's service and bill needs ONE authority every
 * browser asks: this table.
 *
 * ## One execution per request, in the schema
 *
 * `active_slot` is 1 for every execution that holds the request — claimed,
 * verified, or attempted with an unknown result — and NULL only for one
 * Starlink definitely refused, under `UNIQUE (submission_id, active_slot)`:
 * the device the supplier handoffs and the activation jobs use. The claim
 * also locks the request row first, so two claims are decided one after the
 * other; the index is the last word if anything ever skips the lock.
 *
 * ## The grant is also the record that a write may have happened
 *
 * The Extension sends the provider write only after the claim committed, so a
 * `claimed` row is LEVANT's durable knowledge that the request entered
 * provider execution. `lease_expires_at` bounds how long that is "in
 * progress"; after it an unreported claim reads as unresolved — it is never
 * released, because a page that crashed after the claim may have sent the
 * write. Nothing here ever lets one request send the change twice.
 *
 *   claimed               granted; a write may be in flight
 *   verified              Starlink read back the target, nothing pending — final
 *   verification_unknown  a write may have landed; only a READ may still prove it
 *   refused               Starlink definitely refused, nothing changed — releases
 *                         the request for a deliberate new attempt
 *
 * `correlation_id` is the operation's correlation: its event, its sync and its
 * read-only follow-up carry it, and a live sync that reads the target under
 * it marks the execution verified (`verified_via = provider_sync`).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('intake_plan_change_executions', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id');
            $table->uuid('correlation_id');
            $table->unsignedBigInteger('submission_id');
            // RESTRICT, not cascade: this row is the only durable record that a
            // Starlink write was granted, made, or may have landed. Requests
            // are soft-deleted; a hard delete must not take that with it.
            $table->foreign('submission_id', 'intake_plan_exec_submission_fk')
                ->references('id')->on('intake_submissions')->restrictOnDelete();
            // What was granted, as the request said it at that revision.
            $table->string('submission_reference', 32);
            $table->unsignedInteger('command_revision');
            $table->string('current_package', 16);
            $table->string('target_package', 16);
            $table->unsignedBigInteger('starlink_account_id')->nullable();
            $table->foreign('starlink_account_id', 'intake_plan_exec_account_fk')
                ->references('id')->on('starlink_accounts')->nullOnDelete();
            $table->string('account_number', 32);
            $table->unsignedBigInteger('executed_by_user_id')->nullable();
            $table->foreign('executed_by_user_id', 'intake_plan_exec_user_fk')
                ->references('id')->on('users')->nullOnDelete();
            $table->string('state', 24)->default('claimed');
            $table->unsignedTinyInteger('active_slot')->nullable()->default(1);
            $table->timestamp('claimed_at');
            $table->timestamp('lease_expires_at');
            $table->timestamp('reported_at')->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->string('verified_via', 16)->nullable();
            $table->unsignedSmallInteger('provider_http_status')->nullable();
            $table->json('provider_error_codes')->nullable();
            $table->timestamps();

            $table->unique('public_id', 'intake_plan_exec_public_unique');
            $table->unique('correlation_id', 'intake_plan_exec_correlation_unique');
            $table->unique(['submission_id', 'active_slot'], 'intake_plan_exec_one_active');
            $table->index(['state', 'claimed_at'], 'intake_plan_exec_state_index');
        });

        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE intake_plan_change_executions ADD CONSTRAINT intake_plan_exec_state_chk CHECK (state IN ('claimed','verified','verification_unknown','scheduled','refused'))");
            // Every state but a definite refusal holds the request. `IS NOT
            // NULL` is spelled out: a CHECK whose expression is NULL passes,
            // and `NULL = 1` is NULL — without it a holder with no slot (a
            // verified change the index no longer guards) was accepted.
            DB::statement("ALTER TABLE intake_plan_change_executions ADD CONSTRAINT intake_plan_exec_slot_chk CHECK ((state = 'refused' AND active_slot IS NULL) OR (state <> 'refused' AND active_slot IS NOT NULL AND active_slot = 1))");
            DB::statement("ALTER TABLE intake_plan_change_executions ADD CONSTRAINT intake_plan_exec_package_chk CHECK (current_package IN ('100gb','unlimited') AND target_package IN ('100gb','unlimited') AND current_package <> target_package)");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('intake_plan_change_executions');
    }
};
