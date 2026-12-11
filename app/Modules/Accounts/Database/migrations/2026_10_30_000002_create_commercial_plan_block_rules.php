<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Which block sizes a `data_blocks` plan sells and how many of each a
 * configuration may carry. One row per (plan, size). The limits are entered by
 * an administrator; `provider_product_id`, when set, names the captured
 * `data_block` SKU the size corresponds to. Neither grants a provider write.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('commercial_plan_block_rules', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('commercial_plan_id')
                ->constrained('commercial_plans', 'id', 'cpbr_plan_fk')
                ->restrictOnDelete();
            $table->unsignedInteger('block_size_gb');
            $table->unsignedSmallInteger('min_quantity')->default(0);
            $table->unsignedSmallInteger('max_quantity');
            $table->foreignId('provider_product_id')->nullable()
                ->constrained('provider_products', 'id', 'cpbr_product_fk')
                ->restrictOnDelete();
            $table->timestamps();

            $table->unique(['commercial_plan_id', 'block_size_gb'], 'cpbr_plan_size_unique');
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
        Schema::dropIfExists('commercial_plan_block_rules');
    }
};
