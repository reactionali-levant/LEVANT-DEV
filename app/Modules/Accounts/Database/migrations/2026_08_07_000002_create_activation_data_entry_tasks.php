<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The queue of accounts waiting for their provider details.
 *
 * An activation ends with an account marked active and a customer told so — and
 * with the provider's own identifiers still unknown to us. Somebody has to enter
 * them, and until now the only record that this was outstanding was a person
 * remembering.
 *
 * ## Why a table rather than a status on the account
 *
 * The account already carries several status columns and every one of them
 * means something to a different workflow: `allocation_status` is the
 * inventory's, `service_status` is the provider's, `inventory_service_status` is
 * the machine's. Adding a fourth meaning to one of them is how a filter written
 * for one workflow starts hiding rows from another.
 *
 * A work item is also a different lifetime from an account. It is created by one
 * event, completed once, and then historical; the account outlives it and is
 * edited by everybody.
 *
 * ## One item per activation, forever
 *
 * `activation_job_id` is unique. The activation transition is reachable from a
 * Telegram button and from the web, both of them retryable, and both of them
 * reached by people who press twice when nothing appears to happen. A second
 * work item for one activation would put the same account in the queue twice
 * and let two people enter conflicting details against it.
 *
 * The uniqueness is on the *activation*, not the account: an account that is
 * deactivated and activated again later is genuinely a second job with a second
 * set of provider details.
 *
 * ## What is deliberately not here
 *
 * No email, no customer name, no address — nothing copied from the request that
 * the person doing this job does not need. What they need is the account, and
 * the account is one column away. A queue table that accumulates a copy of the
 * customer record is a second place for that data to leak from and a second
 * place for it to go stale.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('activation_data_entry_tasks', function (Blueprint $table): void {
            $table->id();

            /*
             * Named constraints, all of them.
             *
             * `activation_data_entry_tasks_completed_by_user_id_foreign` is 55
             * characters and would fit; `..._activation_job_id_foreign` is 51.
             * Both are under MySQL's 64 today and neither has any margin, and
             * the sibling migration on this branch already failed a production
             * deploy on exactly this. Naming them is cheap insurance against a
             * column rename pushing one over.
             */
            $table->foreignId('activation_job_id')
                ->constrained('intake_activation_jobs', indexName: 'ade_task_job_fk')
                ->cascadeOnDelete();

            $table->foreignId('starlink_account_id')
                ->constrained('starlink_accounts', indexName: 'ade_task_account_fk')
                ->restrictOnDelete();

            // pending | completed. A string rather than an enum so adding a
            // state later is a code change and not a table rewrite.
            $table->string('status', 16)->default('pending');

            $table->timestamp('completed_at')->nullable();
            $table->foreignId('completed_by_user_id')->nullable()
                ->constrained('users', indexName: 'ade_task_completed_by_fk')
                ->nullOnDelete();

            $table->timestamps();

            // One work item per activation. This is the constraint that makes
            // a repeated "تم التفعيل" harmless.
            $table->unique('activation_job_id', 'ade_task_job_unique');

            // The queue's own query: pending items, oldest first.
            $table->index(['status', 'id'], 'ade_task_status_index');

            // "Is this account waiting for details" — asked when a structured
            // message arrives naming it.
            $table->index(['starlink_account_id', 'status'], 'ade_task_account_index');
        });
    }

    public function down(): void
    {
        // Safe: the table records outstanding work and who finished it, and
        // nothing else depends on it. What is lost on a rollback is the queue
        // itself — accounts already activated stay activated, and their
        // provider details, once entered, live on the account. Re-running this
        // migration produces an empty queue rather than the old one, so a
        // rollback after go-live means the outstanding items have to be
        // rebuilt from the activation jobs.
        Schema::dropIfExists('activation_data_entry_tasks');
    }
};
