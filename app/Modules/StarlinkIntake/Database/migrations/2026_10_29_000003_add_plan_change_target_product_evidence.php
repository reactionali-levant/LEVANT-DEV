<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('intake_plan_change_executions', function (Blueprint $table): void {
            $table->string('target_product_id', 128)->nullable()->after('target_package');
            $table->string('service_line_id', 64)->nullable()->after('target_product_id');
            $table->string('subscription_reference_id', 64)->nullable()->after('service_line_id');
        });
    }

    public function down(): void
    {
        Schema::table('intake_plan_change_executions', function (Blueprint $table): void {
            $table->dropColumn(['target_product_id', 'service_line_id', 'subscription_reference_id']);
        });
    }
};
