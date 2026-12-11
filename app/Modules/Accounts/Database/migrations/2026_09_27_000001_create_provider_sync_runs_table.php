<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * One row per logical direct-sync operation, keyed by the extension's UUID.
 *
 * It is the idempotency record and the operational trace, and it is
 * deliberately small: which operation, whose, which account, which mode, the
 * evidence's fingerprint, and the outcome with the NAMES of what changed.
 * No raw Starlink response, no values, no browser or session data — a retry
 * is recognised by the digest, and the history of values lives in
 * `audit_events` where the existing conventions already govern it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('provider_sync_runs', function (Blueprint $table): void {
            $table->id();

            // The extension's operation UUID. UNIQUE, so a replay and a race
            // are both settled by the index rather than by a read.
            $table->uuid('client_operation_id')->unique();

            // Nullable on delete, like the billing reservations: a run must
            // not block the user-deletion flow, and `audit_events` keeps who.
            $table->foreignId('actor_user_id')->nullable()->constrained('users')->nullOnDelete();

            // sha256 of the normalised snapshot: the same id with a different
            // digest is a different request wearing a used id, and is refused.
            $table->char('snapshot_digest', 64);

            $table->string('mode', 8);
            $table->string('status', 16);
            $table->string('outcome', 48)->nullable();

            $table->foreignId('starlink_account_id')->nullable()->constrained('starlink_accounts')->nullOnDelete();

            // The number the company alias named — kept as the historical fact
            // of what was asked, even when no account carried it.
            $table->string('provider_account_number', 32)->nullable();

            // Field NAMES and warning codes only.
            $table->json('changed_fields')->nullable();
            $table->json('warnings')->nullable();

            // What the caller was told, for an exact replay. Built from the
            // outcome, the names and the account number — never field values.
            $table->json('result')->nullable();

            $table->string('extension_version', 32)->nullable();

            // When the browser read Starlink, by the browser's clock — for
            // diagnosis only; nothing is decided by a client's clock.
            $table->timestamp('observed_at')->nullable();

            $table->timestamp('started_at');
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->index(['starlink_account_id', 'created_at'], 'provider_sync_runs_account_idx');
            $table->index(['outcome', 'created_at'], 'provider_sync_runs_outcome_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('provider_sync_runs');
    }
};
