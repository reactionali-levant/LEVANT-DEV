<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * LEVANT's selling price for ONE block of a size on a plan, versioned exactly
 * like `commercial_plan_prices`: append-only, a revision closes the open row,
 * and the DB keeps at most one open version per (plan, size, currency) through
 * the generated `open_key`. Entered by an administrator — never derived from
 * the provider's block price, which is a reference only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('commercial_block_prices', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('commercial_plan_id')
                ->constrained('commercial_plans', 'id', 'cbp_plan_fk')
                ->restrictOnDelete();
            $table->unsignedInteger('block_size_gb');
            $table->char('currency', 3);
            $table->unsignedTinyInteger('minor_unit_exponent');
            $table->bigInteger('unit_sell_price_minor');
            $table->timestamp('effective_from');
            $table->timestamp('effective_to')->nullable();
            $table->string('open_key', 3)
                ->storedAs('case when effective_to is null then currency else null end')
                ->nullable();
            $table->timestamps();

            $table->index(['commercial_plan_id', 'block_size_gb', 'effective_from'], 'cbp_plan_size_from_index');
            $table->unique(['commercial_plan_id', 'block_size_gb', 'open_key'], 'cbp_one_open_per_size');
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
        Schema::dropIfExists('commercial_block_prices');
    }
};
