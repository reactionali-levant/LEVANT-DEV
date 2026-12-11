<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which billing CYCLE a supplier payment is for, snapshotted at registration.
 *
 * ## Why these are new columns and not the existing ones
 *
 * `billing_month` is the month the money is FILED under — `Y-m` of `paid_on`,
 * what the daily cards group by, what the month filter and the multi-day export
 * read. `due_date` is the legacy invoice-date scalar with known-ambiguous
 * history. Neither can absorb "which invoice period was being paid" without
 * silently changing what every existing total means.
 *
 * ## Why they are snapshots
 *
 * The cycle is read from the account's payment-attempt history: the oldest
 * failure after the last success. Once the supplier actually pays, that same
 * history answers differently — the new success becomes the boundary — so the
 * answer has to be written down at registration together with the two
 * timestamps it was read from. Without the anchor and the previous success
 * stored, nobody could later check the number against the provider.
 *
 * Additive and nullable throughout. Every existing row keeps NULL: there is no
 * backfill, because nothing in this database records what an old account's
 * attempt history looked like on the day it was captured, and inferring one
 * from a month or an amount would launder a guess into a financial column.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('provider_billing_entries', function (Blueprint $table): void {
            // `YYYY-MM` of the anchor failure. The business cycle being paid for.
            $table->string('billing_period_month', 7)->nullable()->after('billing_month');

            // `resolved` | `unresolved`, plus why. Explicit rather than inferred
            // from a null month, so "the provider history was unusable" is
            // distinguishable from "this row predates the feature".
            $table->string('billing_period_state', 16)->nullable()->after('billing_period_month');
            $table->string('billing_period_reason', 48)->nullable()->after('billing_period_state');

            // The evidence the month was read from. Kept so the number can be
            // checked against the provider later without re-deriving it — which
            // would produce a different answer once the payment landed.
            $table->timestamp('billing_period_anchor_failed_at')->nullable()->after('billing_period_reason');
            $table->timestamp('billing_period_previous_paid_at')->nullable()->after('billing_period_anchor_failed_at');

            // The SELECTED account's own `billingDayOfMonth`, as the provider
            // stated it. Snapshotted because the account document can change and
            // a historical due date must not move with it.
            $table->unsignedTinyInteger('billing_day_of_month')->nullable()->after('billing_period_previous_paid_at');

            /*
             * تاريخ الاستحقاق — the cycle month joined to that day, computed
             * once.
             *
             * Stored rather than composed on read: joining a stored day to the
             * wall-clock month would make a historical row mean something
             * different every month it is opened.
             */
            $table->date('billing_due_date')->nullable()->after('billing_day_of_month');

            // The manager ledger is read a cycle at a time.
            $table->index(['billing_period_month', 'superseded_at'], 'pbe_billing_period_idx');
        });
    }

    public function down(): void
    {
        Schema::table('provider_billing_entries', function (Blueprint $table): void {
            $table->dropIndex('pbe_billing_period_idx');
            $table->dropColumn([
                'billing_period_month',
                'billing_period_state',
                'billing_period_reason',
                'billing_period_anchor_failed_at',
                'billing_period_previous_paid_at',
                'billing_day_of_month',
                'billing_due_date',
            ]);
        });
    }
};
