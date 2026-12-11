<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * One sellable combination of a `data_blocks` plan: its block quantities, and
 * whether it is published for New Activation and for Plan Change. Requesters
 * choose among published rows only (owner, 2026-10-30) — never free quantities.
 *
 * `blocks_key` is the canonical spelling of the quantities ("50x2+500x1",
 * sizes ascending, zero quantities omitted), written by the service, so the
 * unique index refuses a second row for the same combination. A configuration
 * is never deleted: quotes and requests reference it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('commercial_plan_configurations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('commercial_plan_id')
                ->constrained('commercial_plans', 'id', 'cpc_plan_fk')
                ->restrictOnDelete();
            $table->string('blocks_key', 128);
            $table->json('block_quantities');
            $table->unsignedInteger('total_data_gb');
            $table->boolean('published_new_activation')->default(false);
            $table->boolean('published_plan_change')->default(false);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();

            $table->unique(['commercial_plan_id', 'blocks_key'], 'cpc_plan_blocks_unique');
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
        Schema::dropIfExists('commercial_plan_configurations');
    }
};
