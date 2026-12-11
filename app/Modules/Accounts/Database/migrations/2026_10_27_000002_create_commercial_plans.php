<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The plans LEVANT sells — managed internally, independent of any provider SKU.
 *
 * A plan carries no price here (prices are versioned in a separate table) and
 * no provider id (mappings are a separate table). Visibility for New Activation
 * and for Plan Change is controlled independently, so a plan can be offered on
 * one path and not the other. Plans are ARCHIVED, never hard-deleted, so every
 * historical request and invoice that names one keeps resolving.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('commercial_plans', function (Blueprint $table): void {
            $table->id();
            // Stable internal key (e.g. legacy-100gb); the code's handle on a plan.
            $table->string('key', 64);
            $table->string('name_ar', 255);
            $table->string('description', 1000)->nullable();
            $table->unsignedInteger('data_allowance_gb')->nullable();
            $table->boolean('is_unlimited')->default(false);
            // draft | active | disabled | archived. A plan imported from a provider
            // capture starts draft until an authorised admin reviews it.
            $table->string('status', 16)->default('draft');
            $table->boolean('visible_in_new_activation')->default(false);
            $table->boolean('visible_in_plan_change')->default(false);
            $table->unsignedInteger('sort_order')->default(0);
            // Extensible eligibility: a coarse service-type and a JSON bag of
            // further constraints, read by the catalog query, never guessed.
            $table->string('service_type', 32)->nullable();
            $table->json('eligibility')->nullable();
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();

            $table->unique('key', 'commercial_plans_key_unique');
            $table->index('status', 'commercial_plans_status_index');
            $table->index(['status', 'sort_order'], 'commercial_plans_status_sort_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('commercial_plans');
    }
};
