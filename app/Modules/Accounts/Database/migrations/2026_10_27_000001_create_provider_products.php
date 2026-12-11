<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Starlink's own products, captured read-only and kept SEPARATE from the plans
 * LEVANT sells. One row is one provider SKU in one region: a subscription plan,
 * a terminal-access fee, Standby, or a data block — never flattened into one
 * kind, because an access fee is not a plan and Standby is not a plan at all.
 *
 * Additive and dormant: nothing reads this while `PLANS_DYNAMIC_CATALOG_ENABLED`
 * is off. It replaces no existing table and the legacy `ProviderPlanValue`
 * allow-list stays the source of truth for Phase 1.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('provider_products', function (Blueprint $table): void {
            $table->id();
            // The provider SKU exactly as captured (e.g. cy-consumer-subscription-roam-100-0526).
            $table->string('product_id', 128);
            $table->string('region_code', 16);
            // The provider's own currency for this region; null until a capture states it.
            $table->char('currency', 3)->nullable();
            // subscription_plan | access_fee | standby | data_block | unknown — never conflated.
            $table->string('product_type', 24)->default('unknown');
            $table->boolean('is_standby')->default(false);
            $table->unsignedInteger('data_allowance_gb')->nullable();
            $table->boolean('is_unlimited')->default(false);
            // Reference amounts in the currency's MINOR units (integer, never float).
            // Tax-inclusive and tax-exclusive kept apart, as the provider reports both.
            $table->bigInteger('reference_price_minor')->nullable();
            $table->bigInteger('reference_price_tax_excl_minor')->nullable();
            // Minor-unit exponent for `currency` (2 for EUR/USD, 0 for JPY, 3 for KWD),
            // stored with the row so a minor-units value is never ambiguous.
            $table->unsignedTinyInteger('minor_unit_exponent')->default(2);
            $table->string('display_name', 255)->nullable();
            $table->json('metadata')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamps();

            // A SKU is unique within its region; the same SKU never names two
            // products, and two regions never collide on one row.
            $table->unique(['product_id', 'region_code'], 'provider_products_sku_region_unique');
            $table->index('region_code', 'provider_products_region_index');
            $table->index('product_type', 'provider_products_type_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('provider_products');
    }
};
