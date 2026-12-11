<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The classification invoice export: four additive tables, nothing rewritten.
 *
 * LEVANT bills its classifications twice a month from what the SUPPLIER was
 * charged. The population is `provider_billing_entries` — never the account
 * table — and the presentation resolves each entry's CURRENT account, so none
 * of this duplicates master data.
 *
 * ## Why four tables and not one
 *
 * Each answers a different question and only one of them is per-row:
 *
 *   split_policies  which split day was in force FROM a given month onwards
 *   months          which split day a month is FIXED at, once it is invoiced
 *   batches         which period was generated, when, by whom, where the ZIP is
 *   items           which entries were in it, and what they looked like then
 *
 * ## The split day is effective-dated, not a current setting
 *
 * This started as a singleton holding "the split day", with a month's value
 * pinned on change so the CURRENT month could not be reinterpreted. That is
 * correct for the current month and wrong for every older one that was never
 * generated.
 *
 * September, October and November all run at 15 and nobody invoices them.
 * Management changes the split to 10 during November. Under a singleton,
 * November gets pinned at 15 and the setting becomes 10 — and when Finance
 * generates October for the first time in January, October has no anchor, reads
 * the live setting, and comes back as 1-10 / 11-31. A closed financial period
 * silently reinterpreted by a policy written after it ended.
 *
 * So the policy is a short history keyed by the month it takes effect from. A
 * change made during October writes `effective_from_month = 2026-11`, and
 * October keeps resolving 15 forever whether or not anybody ever pinned it.
 * This is one table and one `WHERE effective_from_month <= ? ORDER BY ... DESC
 * LIMIT 1` — not a temporal subsystem — and it is the smallest thing that keeps
 * a historical period's meaning fixed.
 *
 * ## `provider_billing_invoice_months` earns its existence twice
 *
 * It is the smallest table here and it does the most work. It FIXES the split
 * day for a month the moment that month is first invoiced, and it is the
 * SERIALIZATION POINT for generating that month's invoices.
 *
 * Fixing it is what makes a mid-month policy change safe even for the month in
 * progress. If the split moved from 15 to 10 on 20 October and generation
 * re-resolved the policy, October's period B would become 11-31 while an
 * invoice for 1-15 already existed — and days 11 to 15 would be billed to a
 * classification twice. Once October is anchored at 15 its two periods are 1-15
 * and 16-31, always, and B = 11-31 is not a period that month can produce.
 *
 * The lock is what makes that hold under concurrency. Two people pressing
 * Generate at the same moment is the ordinary case, not the exotic one: without
 * serialization both read "no anchor yet", both write one, and the disjointness
 * the anchor was supposed to guarantee is decided by whichever transaction
 * committed last. Generation therefore takes `SELECT ... FOR UPDATE` on this
 * row before it resolves any dates, which also serialises the revision
 * decision — so two identical requests cannot both conclude "no batch exists"
 * and manufacture two revisions of the same period.
 *
 * ## A batch belongs to an anchor, structurally
 *
 * `provider_billing_invoice_batches.invoice_month_id` is a FOREIGN KEY, not a
 * repeated `billing_month` string. An official invoice for a month with no
 * anchor is a document generated under no fixed boundary, and the database
 * refuses to represent one rather than trusting every writer to check. The
 * month is read through the relation; duplicating it as a column would create a
 * second answer that can disagree with the anchor's own.
 *
 * ## What is deliberately NOT here
 *
 * No accounting state machine, no payment ledger, no historical snapshot of
 * `starlink_accounts`, no document lifecycle. Generating an invoice is a
 * REPORTING act: it does not mean LEVANT paid the supplier and it never marks a
 * day settled.
 *
 * There is also no `undated_count` on a batch. An entry with no `paid_on`
 * belongs to no period, so a count of them is not a property of period A or
 * period B — and scoping it by `billing_month` would be worse still, because
 * `billing_month` is `Y-m` of `paid_on` BY CONSTRUCTION, so a row that has no
 * `paid_on` carries a month that did not come from a payment date at all. The
 * warning is computed live over current entries with `paid_on IS NULL` and
 * stored nowhere.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->createSplitPolicies();
        $this->createMonths();
        $this->createBatches();
        $this->createBatchItems();
    }

    public function down(): void
    {
        // Children first: items reference batches, batches reference months.
        Schema::dropIfExists('provider_billing_invoice_batch_items');
        Schema::dropIfExists('provider_billing_invoice_batches');
        Schema::dropIfExists('provider_billing_invoice_months');
        Schema::dropIfExists('provider_billing_invoice_split_policies');
    }

    /**
     * Which split day applies from a given month onwards.
     *
     * Keyed by the month it takes EFFECT from rather than the day it was typed,
     * because the question every resolution asks is "what was in force for this
     * billing month" and a timestamp would have to be translated into that
     * answer at every call site.
     *
     * `effective_from_month` is UNIQUE: two policies effective from one month
     * is a contradiction, and letting it exist would make the resolution order
     * decide which of them counts.
     */
    private function createSplitPolicies(): void
    {
        if (Schema::hasTable('provider_billing_invoice_split_policies')) {
            return;
        }

        Schema::create('provider_billing_invoice_split_policies', function (Blueprint $table): void {
            $table->id();
            // `YYYY-MM`, the first month this policy governs.
            $table->char('effective_from_month', 7)->unique('pbisp_effective_month_unique');
            // 1-27 is enforced in the application; the column is deliberately
            // not CHECKed against a month length because the legal maximum
            // depends on which month it is applied to.
            $table->unsignedTinyInteger('split_day');
            /*
             * The FK is named explicitly, and so is the one on batch items.
             * Laravel derives `<table>_<column>_foreign`, which here is 66
             * characters against MySQL's 64-byte identifier limit — the
             * migration simply will not run. SQLite has no such limit, so the
             * whole default suite was green over a schema production could not
             * create.
             */
            $table->foreignId('updated_by_user_id')->nullable()
                ->constrained(table: 'users', indexName: 'pbisp_updated_by_fk')->nullOnDelete();
            $table->timestamps();
        });
    }

    /** The fixed split for one month, and the row generation locks. */
    private function createMonths(): void
    {
        if (Schema::hasTable('provider_billing_invoice_months')) {
            return;
        }

        Schema::create('provider_billing_invoice_months', function (Blueprint $table): void {
            $table->id();
            // `YYYY-MM`. Unique because it is the lock: two rows for one month
            // would be two locks, which is no lock at all.
            $table->char('billing_month', 7)->unique('pbim_month_unique');
            $table->unsignedTinyInteger('split_day');
            $table->foreignId('pinned_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    /** One generated period, at one revision. */
    private function createBatches(): void
    {
        if (Schema::hasTable('provider_billing_invoice_batches')) {
            return;
        }

        Schema::create('provider_billing_invoice_batches', function (Blueprint $table): void {
            $table->id();
            /*
             * restrictOnDelete: an anchor with generated invoices under it is
             * the definition of a month whose boundary is settled, and removing
             * it would orphan financial documents from the rule that produced
             * them.
             */
            $table->foreignId('invoice_month_id')
                ->constrained('provider_billing_invoice_months')->restrictOnDelete();
            // 'a' = day 1 to the split, 'b' = the day after to month end.
            $table->char('period_index', 1);
            $table->unsignedInteger('revision');

            /*
             * The resolved dates are EVIDENCE of what was generated, not the
             * identity. Identity is (month anchor, period_index, revision) —
             * dates that disagreed with the anchor would be a bug, and storing
             * them is how that bug becomes visible instead of silent.
             */
            $table->date('period_start');
            $table->date('period_end');
            $table->unsignedTinyInteger('split_day_used');

            $table->unsignedInteger('entry_count');
            $table->unsignedInteger('classification_file_count');
            /*
             * Rows whose account has no classification, or which have no
             * account at all. Unlike undated rows these ARE in a file —
             * غير_مصنف — so the count is a property of this period and belongs
             * on this row.
             */
            $table->unsignedInteger('unclassified_count');
            $table->decimal('total_customer_due_usd', 14, 2);

            /*
             * NOT NULL, both of them. A committed revision without its archive
             * is a financial document the system claims exists and cannot
             * produce, so the invariant lives in the schema rather than in every
             * writer's memory: the generator builds the ZIP inside the
             * transaction and a failure rolls the revision back with it.
             *
             * Cheap to state now and expensive later — this migration has never
             * been deployed, so there are no existing rows to backfill.
             */
            $table->string('zip_disk_path', 255);
            $table->char('zip_sha256', 64);

            $table->foreignId('generated_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('generated_at');
            $table->timestamps();

            $table->unique(['invoice_month_id', 'period_index', 'revision'], 'pbib_period_revision_unique');
            // The read every screen makes: the latest revision of one period.
            $table->index(['invoice_month_id', 'period_index', 'revision'], 'pbib_latest_idx');
        });
    }

    /**
     * Which entries a batch contained, and what they looked like then.
     *
     * The two fingerprints are the whole diff mechanism. They are kept apart
     * because Finance needs to tell "the supplier corrected an amount" from
     * "somebody moved this device to another classification" — operationally
     * different events that a single hash would collapse into "something
     * changed".
     */
    private function createBatchItems(): void
    {
        if (Schema::hasTable('provider_billing_invoice_batch_items')) {
            return;
        }

        Schema::create('provider_billing_invoice_batch_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('batch_id')
                ->constrained('provider_billing_invoice_batches')->cascadeOnDelete();
            /*
             * restrictOnDelete, not cascade. Provider billing rows are removed
             * LOGICALLY (`deleted_at`), never physically, so a real delete here
             * would mean something has gone wrong upstream — and silently
             * dropping the evidence of what an invoice contained is the last
             * thing that should happen in that case.
             */
            $table->foreignId('provider_billing_entry_id')
                ->constrained(table: 'provider_billing_entries', indexName: 'pbibi_entry_fk')
                ->restrictOnDelete();

            $table->char('billing_fingerprint', 64);
            $table->char('master_data_fingerprint', 64);

            // The grouping actually used, so a later move is detectable as a
            // move rather than inferred from today's account row.
            $table->foreignId('classification_id')->nullable()
                ->constrained('classifications')->nullOnDelete();

            $table->decimal('customer_due_usd', 12, 2);

            $table->timestamps();

            // One entry appears at most once in a batch.
            $table->unique(['batch_id', 'provider_billing_entry_id'], 'pbibi_batch_entry_unique');
            $table->index('provider_billing_entry_id', 'pbibi_entry_idx');
        });
    }
};
