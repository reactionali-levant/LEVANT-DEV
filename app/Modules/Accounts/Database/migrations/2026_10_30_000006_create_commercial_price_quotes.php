<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The frozen price of one requested configuration, written when the request is
 * submitted and never changed afterwards: plan, quantities, the method that
 * priced it, every price version it used with its unit amount, and the final
 * selling price. A later price or rule change creates new versions; it cannot
 * reach a quote, so an approved request or an issued invoice is never
 * re-priced.
 *
 * Accounts and invoice items reference the quote the way they reference a
 * fixed plan's `commercial_plan_prices` row. An account carries at most one of
 * the two (enforced by its only writers); an invoice item freezes whichever it
 * was billed from.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('commercial_price_quotes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('commercial_plan_id')
                ->constrained('commercial_plans', 'id', 'cpq_plan_fk')
                ->restrictOnDelete();
            $table->foreignId('commercial_plan_configuration_id')
                ->constrained('commercial_plan_configurations', 'id', 'cpq_configuration_fk')
                ->restrictOnDelete();
            $table->string('direction', 16);
            $table->json('block_quantities');
            $table->unsignedInteger('total_data_gb');
            $table->char('currency', 3);
            $table->unsignedTinyInteger('minor_unit_exponent');
            $table->string('pricing_basis', 24);
            $table->foreignId('configuration_price_id')->nullable()
                ->constrained('commercial_configuration_prices', 'id', 'cpq_configuration_price_fk')
                ->restrictOnDelete();
            $table->foreignId('base_price_id')->nullable()
                ->constrained('commercial_plan_prices', 'id', 'cpq_base_price_fk')
                ->restrictOnDelete();
            $table->json('components');
            $table->bigInteger('final_sell_price_minor');
            $table->string('name_snapshot', 160);
            $table->timestamps();
        });

        Schema::table('starlink_accounts', function (Blueprint $table): void {
            $table->foreignId('commercial_price_quote_id')->nullable()->after('commercial_plan_price_id')
                ->constrained('commercial_price_quotes', 'id', 'starlink_accounts_price_quote_fk')
                ->restrictOnDelete();
        });

        Schema::table('provider_billing_invoice_batch_items', function (Blueprint $table): void {
            $table->foreignId('commercial_price_quote_id')->nullable()->after('commercial_plan_price_id')
                ->constrained('commercial_price_quotes', 'id', 'pbibi_price_quote_fk')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        // Any data-block plan is live catalogue state: older code would offer
        // its BASE price as the whole product, and a filed quote or an
        // attempt's quote link would be lost. Every migration of this change
        // refuses on the same condition, so the first one rolled back stops
        // the rollback before anything is dropped — never half-way.
        if (Schema::hasColumn('commercial_plans', 'configuration_kind')
            && DB::table('commercial_plans')->where('configuration_kind', 'data_blocks')->exists()) {
            throw new RuntimeException('Data-block plans exist; retain this additive schema during rollback.');
        }
        // A quote is the frozen price of a filed request and possibly of an
        // issued invoice. Never drop that evidence to fit the old schema.
        if (DB::table('commercial_price_quotes')->exists()) {
            throw new RuntimeException('Commercial price quotes exist; retain this additive schema during rollback.');
        }

        // SQLite names no foreign key, so it is dropped by its column there.
        $sqlite = DB::getDriverName() === 'sqlite';
        Schema::table('provider_billing_invoice_batch_items', function (Blueprint $table) use ($sqlite): void {
            $table->dropForeign($sqlite ? ['commercial_price_quote_id'] : 'pbibi_price_quote_fk');
            $table->dropColumn('commercial_price_quote_id');
        });
        Schema::table('starlink_accounts', function (Blueprint $table) use ($sqlite): void {
            $table->dropForeign($sqlite ? ['commercial_price_quote_id'] : 'starlink_accounts_price_quote_fk');
            $table->dropColumn('commercial_price_quote_id');
        });
        Schema::dropIfExists('commercial_price_quotes');
    }
};
