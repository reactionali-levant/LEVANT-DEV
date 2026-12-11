<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The server-side half of billing-mailbox selection.
 *
 * Until now the choice was made in a browser: six hard-coded candidates and a
 * hand-edited deny-list (extensions/levant-ops-report/content.js:1085, :1146).
 * A client cannot enforce "at most 75 accounts per mailbox" because it can see
 * one account, not the seventy-five sharing the mailbox — so the rule was not
 * enforced at all, and two employees clicking together both took the same slot.
 *
 * Two tables, no column on `starlink_accounts`: a reservation is not account
 * state. It exists only for the window between the server choosing a mailbox
 * and the extension finishing the Starlink write, and it disappears either way.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('billing_account_reservations', function (Blueprint $table): void {
            $table->id();

            // The client-facing handle. A ULID rather than the row id, so a
            // future endpoint neither exposes how many reservations exist nor
            // lets one be guessed by counting.
            $table->char('public_id', 26)->unique();

            // Canonical dot form, `BillingAccountKey`'s output and nothing else.
            $table->string('billing_account', 32);
            $table->unsignedTinyInteger('billing_day');

            $table->foreignId('starlink_account_id')
                ->constrained('starlink_accounts')
                ->cascadeOnDelete();

            /*
             * `nullOnDelete`, deliberately.
             *
             * `UserDeletionService` treats a RESTRICT foreign key as a business
             * blocker that refuses to delete a user at all. A reservation lives
             * for ten minutes and is not operational history, so it must never
             * join that list — losing its actor attribution when an account is
             * deleted is the correct trade, and the audit row keeps the record.
             */
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();

            $table->string('status', 16);

            /*
             * 1 while the reservation holds a slot, NULL once it is committed,
             * released or expired.
             *
             * The repository's established idiom for "at most one active row",
             * from `intake_activation_jobs` — UNIQUE (account, active_slot) and
             * UNIQUE (identifier, active_slot). NULLs are distinct in both MySQL
             * and SQLite, so any number of settled rows coexist while exactly
             * one live one is possible. A read-based check would pass whether or
             * not it existed; this holds when two connections both find nothing.
             */
            $table->unsignedTinyInteger('active_slot')->nullable();

            $table->timestamp('expires_at');
            $table->timestamp('committed_at')->nullable();
            $table->timestamps();

            $table->unique(['starlink_account_id', 'active_slot'], 'billing_reservation_account_active_unique');
            $table->index(['billing_account', 'active_slot'], 'billing_reservation_account_key_idx');
            $table->index(['billing_day', 'active_slot'], 'billing_reservation_day_idx');
        });

        /*
         * One row per billing day, locked with SELECT … FOR UPDATE to serialise
         * every allocator working on that family.
         *
         * Not a cache lock: the production cache driver is not a correctness
         * guarantee this codebase controls, and the brief's own rule is to
         * prefer database correctness. Not `lockForUpdate` on the reservation
         * rows either — a family with zero reservations has nothing to lock,
         * and that is precisely the case where two workers both count 74 and
         * both take the 75th slot.
         */
        Schema::create('billing_allocation_locks', function (Blueprint $table): void {
            $table->unsignedTinyInteger('billing_day')->primary();
        });

        /*
         * The only WHERE this feature issues against the estate table:
         * `billing_account IN (…) OR billing_account LIKE 'bg.2.%'`. Leading
         * wildcards never appear, so the index is usable. The column had none
         * — the ten indexes added with it in 2026_07_25_000003 do not include
         * it, because nothing queried it until now.
         */
        Schema::table('starlink_accounts', function (Blueprint $table): void {
            $table->index('billing_account', 'starlink_accounts_billing_account_idx');
        });
    }

    public function down(): void
    {
        Schema::table('starlink_accounts', function (Blueprint $table): void {
            $table->dropIndex('starlink_accounts_billing_account_idx');
        });

        Schema::dropIfExists('billing_allocation_locks');
        Schema::dropIfExists('billing_account_reservations');
    }
};
