<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Empty by design: deploying code neither approves a signature nor enables sync.
        Schema::create('provider_fixed_plan_read_maps', function (Blueprint $table): void {
            $table->id();
            $table->string('base_product_id', 255)->index();
            $table->string('family', 64);
            $table->json('recurring_blocks');
            $table->foreignId('commercial_plan_id')->constrained('commercial_plans')->restrictOnDelete();
            $table->foreignId('commercial_plan_price_id')->constrained('commercial_plan_prices')->restrictOnDelete();
            $table->char('approved_currency', 3);
            $table->boolean('enabled')->default(false);
            $table->foreignId('reviewed_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamp('valid_from');
            $table->timestamp('valid_to')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('provider_fixed_plan_read_maps');
    }
};
