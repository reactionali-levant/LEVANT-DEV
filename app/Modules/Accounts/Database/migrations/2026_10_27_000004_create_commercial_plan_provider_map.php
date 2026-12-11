<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The configurable, identifier-based mapping between a LEVANT commercial plan
 * and a Starlink provider product. Never name-based.
 *
 * The ambiguity that matters is provider → plan: a provider product, in a
 * region, for a direction and account scope, must resolve to AT MOST ONE
 * commercial plan — otherwise a captured line could not be told which plan it
 * is. That is the unique constraint below. The reverse (one plan ↔ several
 * SKUs) is legitimate: the 100 GB plan maps to the pre-0526 SKU and the current
 * one; which SKU a future WRITE picks is a later phase's selection, not this
 * table's ambiguity.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('commercial_plan_provider_map', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('commercial_plan_id')
                ->constrained('commercial_plans', 'id', 'cppm_plan_fk')
                ->restrictOnDelete();
            $table->foreignId('provider_product_id')
                ->constrained('provider_products', 'id', 'cppm_product_fk')
                ->restrictOnDelete();
            $table->string('region_code', 16);
            $table->string('service_type', 32)->nullable();
            // plan_change | new_activation | both — the operation(s) this mapping serves.
            $table->string('direction', 16)->default('both');
            // null = any account; a specific account number constrains the mapping.
            $table->string('account_constraint', 64)->nullable();
            // Generated scope key: the account constraint, or '' for the any-account
            // scope (a real constraint is never empty — the service maps '' to null).
            // A plain UNIQUE on the nullable account_constraint would NOT forbid two
            // global duplicates, because both MySQL and SQLite treat NULLs as
            // distinct in a unique index; keying on '' closes that, at the DB.
            $table->string('account_key', 64)
                ->storedAs("coalesce(account_constraint, '')");
            $table->timestamps();

            // provider product + region + direction + account scope → at most one row,
            // enforced for the global scope too via account_key. (Overlap across
            // directions and across plans is a semantic rule the service's locked
            // guard and the cross-plan resolver enforce — not a literal key collision.)
            $table->unique(
                ['provider_product_id', 'region_code', 'direction', 'account_key'],
                'cppm_product_scope_unique',
            );
            $table->index('commercial_plan_id', 'cppm_plan_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('commercial_plan_provider_map');
    }
};
