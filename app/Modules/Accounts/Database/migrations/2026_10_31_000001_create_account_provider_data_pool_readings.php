<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The latest clean LIVE read of an account's data pool — a Priority line's
 * recurring blocks and this cycle's — beside `account_provider_plan_readings`.
 * Evidence only: nothing here prices, classifies or changes an account, and no
 * financial value is derived from it.
 *
 * Rollback drops evidence a later sync re-reads; it holds no money and no
 * decision, so nothing else depends on it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('account_provider_data_pool_readings', function (Blueprint $table): void {
            $table->foreignId('starlink_account_id')->primary()->constrained('starlink_accounts', 'id', 'apdpr_account_fk')->cascadeOnDelete();
            $table->string('service_line_id', 64)->nullable();
            $table->string('subscription_reference_id', 64)->nullable();
            // Null: the line was read and has no pool — not a Priority line.
            $table->string('data_pool_id', 64)->nullable();
            $table->string('base_product_id', 128)->nullable();
            $table->string('data_product_type', 16)->nullable();
            // [{product_id, units, unit_bytes}] — Starlink's reservedDataBlocks.
            $table->json('recurring_blocks')->nullable();
            // [{product_id, count, bytes, type, starts_at, expires_at}] — dataBlocks.
            $table->json('current_blocks')->nullable();
            $table->unsignedBigInteger('usage_limit_bytes')->nullable();
            $table->boolean('automatic_top_up')->nullable();
            $table->timestamp('observed_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('account_provider_data_pool_readings');
    }
};
