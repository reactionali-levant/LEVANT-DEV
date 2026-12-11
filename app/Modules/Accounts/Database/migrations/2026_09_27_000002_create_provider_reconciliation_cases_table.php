<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * A direct sync that could not safely write, kept for somebody to reconcile.
 *
 * The minimum a later admin workspace needs and no more: the outcome, the
 * number the company login named, the accounts the evidence pointed at, and
 * the provider identifiers that did the pointing. There is no workflow here —
 * no assignment, no automatic resolution, no comments. A repeated identical
 * finding is ONE open case that counts its sightings, because the same
 * mismatch seen twenty times is one problem.
 *
 * `open_key` is the dedupe fingerprint while the case is open, and NULL once
 * it is resolved, so a unique index can hold "one open case per finding"
 * on MySQL and SQLite alike without a partial index.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('provider_reconciliation_cases', function (Blueprint $table): void {
            $table->id();
            $table->string('outcome', 48);
            $table->string('status', 16);
            $table->char('open_key', 64)->nullable()->unique();

            $table->string('provider_account_number', 32)->nullable();
            $table->foreignId('target_account_id')->nullable()->constrained('starlink_accounts')->nullOnDelete();

            // The OTHER accounts involved — ids only; names and hierarchy are
            // read live by whoever is allowed to see them.
            $table->json('related_account_ids');

            // Provider identifiers and which account holds each; device types.
            // Device identifiers are the same data the accounts table stores.
            $table->json('evidence');

            $table->unsignedInteger('occurrences');
            $table->timestamp('first_seen_at');
            $table->timestamp('last_seen_at');
            $table->foreignId('last_sync_run_id')->nullable()->constrained('provider_sync_runs')->nullOnDelete();
            $table->foreignId('last_actor_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'outcome'], 'provider_reconciliation_cases_status_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('provider_reconciliation_cases');
    }
};
