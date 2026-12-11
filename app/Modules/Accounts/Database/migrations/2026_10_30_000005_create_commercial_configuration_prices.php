<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The fixed FINAL selling price of one configuration (e.g. Local Priority +
 * 2×50GB = 90 USD). It is the whole price: nothing is added to it. Versioned
 * and append-only like every other price, at most one open version per
 * (configuration, currency).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('commercial_configuration_prices', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('commercial_plan_configuration_id')
                ->constrained('commercial_plan_configurations', 'id', 'ccp_configuration_fk')
                ->restrictOnDelete();
            $table->char('currency', 3);
            $table->unsignedTinyInteger('minor_unit_exponent');
            $table->bigInteger('sell_price_minor');
            $table->timestamp('effective_from');
            $table->timestamp('effective_to')->nullable();
            $table->string('open_key', 3)
                ->storedAs('case when effective_to is null then currency else null end')
                ->nullable();
            $table->timestamps();

            $table->index(['commercial_plan_configuration_id', 'effective_from'], 'ccp_configuration_from_index');
            $table->unique(['commercial_plan_configuration_id', 'open_key'], 'ccp_one_open_per_configuration');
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
        Schema::dropIfExists('commercial_configuration_prices');
    }
};
