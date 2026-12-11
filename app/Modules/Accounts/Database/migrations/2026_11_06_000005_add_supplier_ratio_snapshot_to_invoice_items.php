<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('provider_billing_invoice_batch_items', function (Blueprint $table): void {
            // The exact inputs and policy version the supplier-ratio formula used
            // for THIS newly-issued row, frozen so the invoice stays reproducible
            // and a later price edit can never change what was billed. All
            // nullable: a row issued before this feature (the legacy tiered /
            // commercial path) carries none, and its customer_due_usd remains its
            // evidence.
            //   A — the supplier charge in minor units (from provider_billing_entries.amount_usd)
            //   B — the supplier baseline used (effective fixed-plan supplier price at issue)
            //   S — our agreed selling price used
            $table->bigInteger('supplier_amount_minor')->nullable()->after('commercial_price_quote_id');
            $table->bigInteger('supplier_baseline_minor')->nullable()->after('supplier_amount_minor');
            $table->bigInteger('sell_price_minor')->nullable()->after('supplier_baseline_minor');
            // The pricing policy/version that produced customer_due_usd, e.g.
            // 'supplier_ratio_v1'. Lets a future formula change be told apart from
            // the rows priced under this one.
            $table->string('pricing_policy', 40)->nullable()->after('sell_price_minor');
        });
    }

    public function down(): void
    {
        // The inputs an issued invoice was billed on are its evidence: never
        // dropped to fit the older schema while any row carries them.
        if (DB::table('provider_billing_invoice_batch_items')->whereNotNull('pricing_policy')->exists()) {
            throw new RuntimeException('Invoice items carry supplier-ratio inputs; retain this additive schema during rollback.');
        }
        Schema::table('provider_billing_invoice_batch_items', function (Blueprint $table): void {
            $table->dropColumn(['supplier_amount_minor', 'supplier_baseline_minor', 'sell_price_minor', 'pricing_policy']);
        });
    }
};
