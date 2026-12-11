<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A plan is either sold as one fixed product (every plan before this, and the
 * default) or as a base subscription plus data blocks chosen from published
 * configurations. `configuration_kind` is set when the plan is created and never
 * changes: requests, quotes and invoices already filed against a plan must keep
 * meaning what they meant.
 *
 * `pricing_method` applies to `data_blocks` plans only. `fixed` prices each
 * configuration by its own final price; `component` computes base + blocks,
 * except where a configuration has its own fixed price, which then REPLACES the
 * formula and is never added to it (owner, 2026-10-30).
 *
 * `min_total_blocks` is the administrator's rule, not a constant: the 0–9 / 0–40
 * and "at least one block" seen on one Starlink screen are not universal limits.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('commercial_plans', function (Blueprint $table): void {
            $table->string('configuration_kind', 16)->default('fixed');
            $table->string('pricing_method', 16)->nullable();
            $table->unsignedSmallInteger('min_total_blocks')->nullable();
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
        Schema::table('commercial_plans', function (Blueprint $table): void {
            $table->dropColumn(['configuration_kind', 'pricing_method', 'min_total_blocks']);
        });
    }
};
