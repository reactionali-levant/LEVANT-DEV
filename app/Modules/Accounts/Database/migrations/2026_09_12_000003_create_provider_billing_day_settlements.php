<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Whether LEVANT has paid the SUPPLIER for one payment day.
 *
 * ## Not a provider field, and deliberately not near one
 *
 * Every other date on this page describes what the supplier paid STARLINK —
 * `Captured`/`Pending`/`Failed`, `provider_paid_at`, the invoice attribution.
 * This is the other side: what LEVANT owes the supplier and whether it has been
 * transferred. Two obligations, different counterparties, different moments. A
 * `supplier_paid` boolean on `provider_billing_entries` would have sat one
 * column away from `provider_paid_at` and been misread within the month.
 *
 * ## One row per DAY, not per entry
 *
 * The supplier sends LEVANT one invoice per day, so a day settles as a whole.
 * Sixty-six entries on the 8th are one obligation, and a per-entry flag would
 * invent a partial-payment workflow the business does not have — as well as
 * printing «تم الدفع» sixty-six times in a table.
 *
 * ## Why the key carries a SCOPE
 *
 * There is no supplier entity in this database. A "supplier" is a set of
 * `provider_billing_capturers` mailbox assignments, and nothing in the schema
 * says the single settlement pool in production today is the only one there
 * will ever be — two capturer users with disjoint mailboxes are already
 * expressible.
 *
 * `UNIQUE(paid_on)` would therefore be the schema in which onboarding a second
 * supplier silently makes one click settle BOTH of their 8 Septembers, with no
 * later migration able to separate a history that was never recorded
 * separately. `UNIQUE(settlement_scope, paid_on)` costs one string column and
 * makes that distinction expressible.
 *
 * The scope is server-derived and single today — see
 * `ProviderBillingDaySettlementService::SCOPE`. This is capacity, not a
 * multi-supplier feature: there is no supplier table, no scope resolution and
 * no UI for it, because none of that is needed yet and inventing it would be
 * the opposite mistake.
 *
 * ## A revert keeps the row
 *
 * `reverted_at` rather than a delete. "Never settled" and "settled, then
 * corrected" are different claims about a real transfer, and the second one has
 * to survive. The row is reused if the day is settled again, so one day is
 * always one row and the audit log carries the sequence.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('provider_billing_day_settlements', function (Blueprint $table): void {
            $table->id();

            // Which settlement pool this day belongs to. One value today; see
            // the class comment for why the column exists at all.
            $table->string('settlement_scope', 64);

            /*
             * The SAME dimension the day cards group by — `paid_on`, the day
             * the supplier paid Starlink and the day their invoice to LEVANT
             * covers. Never `billing_due_date`, `due_date` or `recorded_at`: if
             * the card says 8 September, this is that 8 September.
             */
            $table->date('paid_on');

            $table->timestamp('paid_at');
            $table->foreignId('paid_by_user_id')->constrained('users')->restrictOnDelete();

            // Null while the settlement stands. Set, never cleared by deletion,
            // when an administrator corrects an accidental click.
            $table->timestamp('reverted_at')->nullable();
            $table->foreignId('reverted_by_user_id')->nullable()
                ->constrained('users')->restrictOnDelete();

            $table->timestamps();

            /*
             * The idempotency guarantee, at the database rather than in the
             * service.
             *
             * A double-clicked button and two admins pressing at once are the
             * ordinary cases, and a check-then-insert loses both races. The
             * service upserts against this index.
             */
            $table->unique(['settlement_scope', 'paid_on'], 'pbds_scope_day_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('provider_billing_day_settlements');
    }
};
