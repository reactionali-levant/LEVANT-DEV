<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Versioned selling prices for a commercial plan. A price is NEVER edited in
 * place: a revision closes the current row (`effective_to`) and inserts a new
 * one, so an issued invoice or a filed request that referenced a version keeps
 * its figure forever. The service enforces at most one open version
 * (`effective_to` null) per (plan, currency) and non-overlapping periods.
 *
 * Money is integer MINOR units plus the currency's exponent — never float,
 * never a decimal column. Selling price and internal cost are separate columns:
 * what the customer pays is not what the supplier charges.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('commercial_plan_prices', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('commercial_plan_id')
                ->constrained('commercial_plans', 'id', 'cpp_plan_fk')
                ->restrictOnDelete();
            // Nullable only to represent the legacy currency-less figures (65/130)
            // faithfully; the pricing service requires a currency for every new
            // version it writes.
            $table->char('currency', 3)->nullable();
            $table->unsignedTinyInteger('minor_unit_exponent')->default(2);
            $table->bigInteger('sell_price_minor');
            $table->bigInteger('cost_minor')->nullable();
            $table->string('billing_cycle', 16)->default('monthly');
            $table->json('fees')->nullable();
            // Tax as integer basis points (0–10000) and/or an explicit minor amount;
            // never a floating rate.
            $table->unsignedInteger('tax_rate_bp')->nullable();
            $table->bigInteger('tax_minor')->nullable();
            $table->timestamp('effective_from');
            $table->timestamp('effective_to')->nullable();
            // The open version's currency key while open, NULL once closed. The DB
            // maintains it, so a UNIQUE index guarantees at most one OPEN version
            // per (plan, currency) even when two concurrent first-ever writers find
            // no existing row to lock — the service's lockForUpdate cannot lock a
            // row that does not yet exist. A currency-less legacy price keys on ''
            // (a real currency is always three letters, never empty), so the legacy
            // rows are covered too; closed rows key NULL and are exempt, so
            // unbounded closed history never collides.
            $table->string('open_key', 3)
                ->storedAs("case when effective_to is null then coalesce(currency, '') else null end")
                ->nullable();
            $table->timestamps();

            $table->index(['commercial_plan_id', 'effective_from'], 'cpp_plan_from_index');
            $table->index(['commercial_plan_id', 'effective_to'], 'cpp_plan_to_index');
            $table->unique(['commercial_plan_id', 'open_key'], 'cpp_one_open_per_plan');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('commercial_plan_prices');
    }
};
