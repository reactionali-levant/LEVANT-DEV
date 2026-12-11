<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Two columns for the cycle's new source of truth. Additive, and nothing moves.
 *
 * The billing cycle stops being inferred from the account's failed payment
 * attempts and starts being read from what Starlink publishes for the account.
 * `billing_period_month` and `billing_due_date` keep their exact meaning — which
 * cycle, and when it fell due — so no existing column changes, no value is
 * rewritten, and every read (the manager's eleven XLSX columns, the ledger, the
 * daily cards, the month filter) is untouched.
 *
 * ## Why a boundary column at all
 *
 * A cycle is proven current by having an end after its start. A terminated
 * account was observed publishing a `previousDueDate` that kept rolling a year
 * past the end of real billing, with `nextDueDate` null — so the boundary is the
 * single fact that separated a live cycle from a rolling ghost. Storing only the
 * start would leave a resolved row impossible to re-audit against the evidence
 * that resolved it.
 *
 * It is called `next_boundary_on` rather than `next_due_on` deliberately. What
 * Starlink calls `nextDueDate` serves us as an exclusive boundary; naming our
 * copy a "due" date would stand a second apparent due date next to
 * `billing_due_date`, which is exactly the ambiguity this workstream exists to
 * remove. **Technical evidence only** — never in the XLSX, never in business UI,
 * never a filter.
 *
 * ## Why a provenance column
 *
 * A confirmed manual correction must outrank a later automatic suggestion. That
 * needs the row to say how its cycle was last decided, and three values are the
 * whole vocabulary:
 *
 *     provider_cycle   decided from provider evidence this server verified
 *     manual           an internal human explicitly corrected it
 *     NULL             unresolved, or historical provenance unknown
 *
 * Who corrected it and when are deliberately NOT stored beside it. `audit_events`
 * is already the authoritative answer to that and every correction writes one
 * inside its own transaction; copying actor and timestamp onto the row would
 * make a second version of a fact that can drift from the first.
 *
 * ## No backfill
 *
 * Every existing row keeps NULL in both columns, and NULL here means exactly
 * what it says: this code does not know how that row's cycle was decided.
 * Labelling historical rows `legacy_payment_history` would be a mass write over
 * financial history dressed up as metadata, and a previous broad repair on this
 * table is the reason that is not done casually.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('provider_billing_entries', function (Blueprint $table): void {
            // The exclusive end of the cycle, as the provider stated it. The
            // proof that the cycle was CURRENT, kept so a resolved row can be
            // checked later against the evidence it came from.
            $table->date('billing_cycle_next_boundary_on')->nullable()->after('billing_due_date');

            // provider_cycle | manual | NULL. See the class docblock.
            $table->string('billing_period_source', 24)->nullable()->after('billing_cycle_next_boundary_on');
        });
    }

    public function down(): void
    {
        Schema::table('provider_billing_entries', function (Blueprint $table): void {
            $table->dropColumn(['billing_cycle_next_boundary_on', 'billing_period_source']);
        });
    }
};
