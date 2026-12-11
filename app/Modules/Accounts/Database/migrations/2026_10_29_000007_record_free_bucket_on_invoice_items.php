<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Whether each invoice item was issued as free (مجاني), recorded rather than
 * re-derived.
 *
 * Owner ruling, 2026-10-31: an issued invoice keeps its historical amounts, and
 * free status applies to billing periods not yet issued, never retroactively.
 * Regenerating an issued period therefore keeps each issued row in the bucket
 * it was issued in, which needs the bucket on the item: the master-data
 * fingerprint is a hash, and the due cannot say it once a commercial price of
 * 0.00 is issued, which a price version allows.
 *
 * Nullable, and nothing is backfilled: an item written before this column
 * carries no recorded bucket, and `ProviderBillingInvoiceBatchItem::issuedFree()`
 * reads it from the evidence that item does carry.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('provider_billing_invoice_batch_items', function (Blueprint $table): void {
            $table->boolean('is_free')->nullable()->after('customer_due_usd');
        });
    }

    public function down(): void
    {
        // The bucket an issued row was issued in keeps its amount after the
        // account's free status changes (DECISIONS, 2026-10-31): never dropped.
        if (DB::table('provider_billing_invoice_batch_items')->whereNotNull('is_free')->exists()) {
            throw new RuntimeException('Invoice rows record their free bucket; retain this additive schema during rollback.');
        }
        Schema::table('provider_billing_invoice_batch_items', function (Blueprint $table): void {
            $table->dropColumn('is_free');
        });
    }
};
