<?php

declare(strict_types=1);

use App\Modules\Accounts\Models\ProviderBillingEntry;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which Starlink invoice a supplier payment actually settled.
 *
 * ## The problem this closes
 *
 * The ledger recorded that $95 was paid and, until now, guessed which invoice
 * it paid — it stored the account's `nextDueDate`, the date of the invoice
 * coming NEXT. That is the one invoice a payment provably did not settle.
 *
 * The case that makes it matter: an April invoice goes unpaid, service is
 * suspended, and in September the supplier settles April. Starlink then issues
 * September's invoice minutes later and the supplier pays that too. Two
 * payments, two different invoices, both recorded in September — and nothing in
 * the row said which was which.
 *
 * Starlink states the relationship exactly. A payment carries
 * `appliedInvoiceNumbers[]`, and each entry matches an invoice's
 * `payableEntityReferenceId`. That is provider-supplied attribution, so nothing
 * here infers by amount, by date proximity, or by "the most recent invoice".
 *
 * ## Why a child table and not columns
 *
 * `appliedInvoiceNumbers` is an ARRAY. One payment can settle several invoices
 * — April and May together — and the provider has been observed doing it.
 *
 * The rule that governs the shape is financial: ONE payment is ONE
 * `provider_billing_entries` row, always. A $190 payment applied to two
 * invoices must never become two $190 rows, which would double the supplier
 * cost in every total, export and reconciliation. So the money stays on the
 * parent and only the attribution fans out.
 *
 * ## What is NOT here
 *
 * A per-invoice payment allocation. Starlink supplies invoice TOTALS, and an
 * invoice total is not "the part of this payment applied to that invoice" —
 * partial payments, credits and deposits all break that equality. Inventing the
 * split would produce numbers that add up on screen and are wrong. Invoice
 * totals are stored as the provider's own facts; the payment amount is not
 * divided.
 *
 * Provider integers are stored RAW. `payableEntityType: 5` and
 * `payableEntityStatus: 2` appear in the evidence with no accompanying legend,
 * and naming them would be inventing a meaning the provider never published.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('provider_billing_entry_invoices', function (Blueprint $table): void {
            $table->id();

            /*
             * Cascade, deliberately.
             *
             * The parent is never hard-deleted — `DELETE` is a logical removal
             * that sets `deleted_at` — so this only fires if a row is genuinely
             * expunged. When that happens an attribution snapshot describing a
             * payment that no longer exists is an orphan, not a record: it
             * carries no amount, no mailbox and no actor of its own.
             */
            // The constraint is named because the generated name
            // (`provider_billing_entry_invoices_provider_billing_entry_id_foreign`)
            // is 65 characters and MySQL refuses identifiers past 64.
            $table->unsignedBigInteger('provider_billing_entry_id');
            $table->foreign('provider_billing_entry_id', 'pbei_entry_foreign')
                ->references('id')->on('provider_billing_entries')
                ->cascadeOnDelete();

            /*
             * `payableEntityReferenceId`, exactly as the provider wrote it.
             *
             * The invoice's identity. Never the month, never the amount — two
             * invoices in the evidence share both.
             */
            $table->string('invoice_number', 128);

            /*
             * The ACC the INVOICE names, which is not necessarily the ACC the
             * capture claimed. Stored so a disagreement is visible as evidence
             * rather than resolved by preferring one of them.
             */
            $table->string('account_number_snapshot', 64)->nullable();

            // `payableEntityCreatedDate` and `paymentDueDate`. The due date is
            // the authoritative one — it is what `due_date` was always trying
            // to be and getting from the wrong field.
            $table->timestamp('invoice_created_at')->nullable();
            $table->date('invoice_due_at')->nullable();

            // The provider's own total for the invoice. NOT the amount of this
            // payment applied to it. See the class comment.
            $table->decimal('invoice_total_amount', 14, 2)->nullable();
            $table->char('invoice_currency', 3)->nullable();

            // Raw provider integers, unnamed on purpose.
            $table->integer('invoice_type_raw')->nullable();
            $table->integer('invoice_status_raw')->nullable();

            $table->timestamps();

            /*
             * One invoice attaches to one payment once.
             *
             * The extension may retry a submission and a provider list may
             * repeat an entry; neither may produce a second attribution row,
             * because a consumer counting invoices would then report a payment
             * that settled the same invoice twice.
             */
            $table->unique(
                ['provider_billing_entry_id', 'invoice_number'],
                'pbei_entry_invoice_unique',
            );

            // The phase-2 hook and the enrichment path: "which payments settled
            // invoices due in this range", answered without a table scan.
            $table->index(['invoice_due_at'], 'pbei_invoice_due_at_index');
            $table->index(['invoice_number'], 'pbei_invoice_number_index');
        });

        Schema::table('provider_billing_entries', function (Blueprint $table): void {
            /*
             * How much the ledger actually knows about which invoice was paid.
             *
             * `legacy` is the default and is the honest answer for every row
             * that exists today: they were captured before any of this and
             * their `due_date` came from the account's NEXT due date, so they
             * describe an invoice that was not the one paid. They are not
             * repaired here — a SQL migration cannot know the provider
             * relationship, and guessing would launder a wrong date into a
             * confident one.
             */
            $table->string('invoice_attribution_state', 24)
                ->default(ProviderBillingEntry::ATTRIBUTION_LEGACY)
                ->after('match_state');

            // Starlink's own timestamp for the payment. Distinct from
            // `recorded_at` (when LEVANT accepted the record) and from any
            // invoice date. `provider_paid_at` already existed and is kept; this
            // records WHY attribution is in the state it is in.
            $table->string('invoice_attribution_note', 190)->nullable()
                ->after('invoice_attribution_state');

            $table->index(['invoice_attribution_state'], 'pbe_attribution_state_index');
        });
    }

    public function down(): void
    {
        Schema::table('provider_billing_entries', function (Blueprint $table): void {
            $table->dropIndex('pbe_attribution_state_index');
            $table->dropColumn(['invoice_attribution_state', 'invoice_attribution_note']);
        });

        Schema::dropIfExists('provider_billing_entry_invoices');
    }
};
