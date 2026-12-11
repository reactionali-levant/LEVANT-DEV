<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What Starlink actually cost us, as recorded by the supplier who paid it.
 *
 * ## Why a table and not two columns
 *
 * LEVANT has been deriving financial truth from operational status, and the two
 * drift: a device activated but not yet reported to Data Entry is paid for and
 * reads as inactive; a device stopped at Starlink still reads as active and gets
 * invoiced to a classification. The supplier's payment is the one fact nobody
 * has to infer, so it is captured directly.
 *
 * `last_paid_amount` on `starlink_accounts` was the tempting shape and is wrong:
 * one account has MANY billing entries over time, and a column keeps only the
 * last one. Monthly reporting needs the history, so the history is the table.
 *
 * ## Snapshots are the point
 *
 * A Starlink transfer issues a NEW `accountReferenceId` for the same dish, so
 * `starlink_accounts.acc_number` changes under a row that already happened.
 * September's export must still show September's ACC. Hence two different
 * things in every row:
 *
 *   starlink_account_id  — the current relational link, nullable, may move
 *   acc_snapshot         — the historical financial fact, never rewritten
 *
 * The same reasoning applies to the billing mailbox: `billing_account` is what
 * was captured, `account_billing_account_snapshot` is what the linked account
 * carried at that moment. When they disagree the row is `billing_account_mismatch`
 * and a human decides — this feature never re-allocates an account.
 *
 * ## Append-oriented
 *
 * Nothing here is edited and nothing is deleted. A correction is a NEW row
 * pointing at the one it replaces; the replaced row gains `superseded_at` and
 * `superseded_by_entry_id` and keeps every original value. Totals and exports
 * read `WHERE superseded_at IS NULL`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('provider_billing_entries', function (Blueprint $table): void {
            $table->id();

            // The client-facing handle — a ULID, so a response never exposes how
            // many entries exist and one cannot be guessed by counting. Same
            // reasoning as `billing_account_reservations.public_id`.
            $table->char('public_id', 26)->unique();

            /*
             * The client's idempotency key, and the whole answer to "the network
             * timed out, did it commit?".
             *
             * UNIQUE at the database, not checked-then-inserted: two in-flight
             * retries both find nothing and both insert otherwise, which is the
             * exact double-charge this column exists to prevent.
             */
            $table->uuid('submission_uuid')->unique();

            /*
             * `nullOnDelete`, deliberately.
             *
             * Deleting an account must not delete the record of money paid for
             * it, and must not become a business blocker that refuses the
             * deletion either. `acc_snapshot` below survives regardless, so the
             * financial fact outlives the relational link.
             */
            $table->foreignId('starlink_account_id')->nullable()
                ->constrained('starlink_accounts')->nullOnDelete();

            // 24 characters is the longest ACC observed in the estate
            // (`ACC-DF-########-#####-##`); 64 leaves room without inviting a
            // free-text column.
            $table->string('acc_snapshot', 64);

            // Canonical dot form, `BillingAccountKey`'s output and nothing else.
            // This is the mailbox the SERVER authorised, never the client's claim.
            $table->string('billing_account', 32);

            // What the linked account carried when this was captured. Null when
            // nothing matched. Evidence for a mismatch, never a correction to it.
            $table->string('account_billing_account_snapshot', 32)->nullable();

            /*
             * Money. DECIMAL, never a float: 0.1 + 0.2 is not 0.3 in binary
             * floating point, and a ledger that cannot add up is worse than no
             * ledger. 12,2 holds any single invoice this business will see.
             */
            $table->decimal('amount_usd', 12, 2);

            // 'YYYY-MM'. Derived server-side from `due_date` and never accepted
            // from a client — see ProviderBillingMonth.
            $table->char('billing_month', 7);
            $table->date('due_date');

            // Provider evidence. Metadata only: none of it may become the
            // business amount, and none of it is customer PII.
            $table->char('provider_currency', 3)->nullable();
            $table->decimal('provider_amount', 14, 2)->nullable();
            $table->string('provider_subject_id', 64)->nullable();
            $table->string('provider_billing_email', 190)->nullable();
            $table->string('provider_payment_public_id', 64)->nullable();
            $table->string('provider_processor_charge_id', 128)->nullable();
            $table->timestamp('provider_paid_at')->nullable();

            // matched | unmatched | billing_account_mismatch
            $table->string('match_state', 32);

            $table->foreignId('recorded_by_user_id')->nullable()
                ->constrained('users')->nullOnDelete();
            $table->timestamp('recorded_at');

            // The correction chain. Both nullable; a plain capture has neither.
            $table->foreignId('corrects_entry_id')->nullable()
                ->constrained('provider_billing_entries')->nullOnDelete();
            $table->foreignId('superseded_by_entry_id')->nullable()
                ->constrained('provider_billing_entries')->nullOnDelete();
            $table->timestamp('superseded_at')->nullable();
            $table->string('correction_reason', 500)->nullable();

            $table->timestamps();

            // The workspace's own query: one month, optionally one mailbox.
            $table->index(['billing_month', 'superseded_at'], 'provider_billing_month_idx');
            $table->index(['billing_account', 'billing_month'], 'provider_billing_mailbox_idx');
            // The duplicate probe, and the context endpoint's lookup.
            $table->index(['acc_snapshot', 'billing_month'], 'provider_billing_acc_month_idx');
            $table->index('starlink_account_id', 'provider_billing_account_idx');
        });

        /*
         * Which billing mailboxes a person may capture for.
         *
         * The supplier's claim about which Starlink login they are signed into
         * cannot be verified — LEVANT has no session on starlink.com. So the
         * claim never grants anything; it only SELECTS among rows here, which an
         * administrator issued. No row means no capture, for anybody.
         */
        Schema::create('provider_billing_capturers', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('billing_account', 32);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['user_id', 'billing_account'], 'provider_billing_capturer_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('provider_billing_capturers');

        // Guarded, because `Schema::table` on a missing table throws while
        // `dropIfExists` does not — so a rollback after a partially applied
        // `up()` would fail on the line meant to clean it up.
        if (Schema::hasTable('provider_billing_entries')) {
            // The self-referencing foreign keys have to go before the table can.
            Schema::table('provider_billing_entries', function (Blueprint $table): void {
                $table->dropForeign(['corrects_entry_id']);
                $table->dropForeign(['superseded_by_entry_id']);
            });
        }

        Schema::dropIfExists('provider_billing_entries');
    }
};
