<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('account_provider_plan_readings', function (Blueprint $table): void {
            $table->foreignId('starlink_account_id')->primary()->constrained('starlink_accounts', 'id', 'appr_account_fk')->cascadeOnDelete();
            $table->string('product_id', 128)->nullable();
            $table->string('service_line_id', 64)->nullable();
            $table->string('subscription_reference_id', 64)->nullable();
            $table->timestamp('observed_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('account_provider_plan_readings');
    }
};
