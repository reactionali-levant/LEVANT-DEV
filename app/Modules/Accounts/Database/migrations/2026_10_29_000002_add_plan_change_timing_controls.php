<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('commercial_plans', function (Blueprint $table): void {
            $table->boolean('plan_change_immediate_enabled')->default(true);
            $table->boolean('plan_change_next_cycle_enabled')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('commercial_plans', function (Blueprint $table): void {
            $table->dropColumn(['plan_change_immediate_enabled', 'plan_change_next_cycle_enabled']);
        });
    }
};
