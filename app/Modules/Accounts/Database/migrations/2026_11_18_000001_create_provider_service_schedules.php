<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('provider_service_schedules', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('starlink_account_id')->unique()->constrained('starlink_accounts')->cascadeOnDelete();
            $table->string('service_line_id');
            $table->string('provider_account_reference');
            $table->char('identity_hash', 64);
            $table->string('kind')->default('provider_service_end');
            $table->string('state');
            $table->dateTime('effective_at', 6)->nullable();
            $table->dateTime('observed_at', 6);
            $table->dateTime('confirmed_at', 6)->nullable();
            $table->boolean('can_resume_service')->nullable();
            $table->string('client_operation_id');
            $table->timestamps(6);
            $table->index(['state', 'effective_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('provider_service_schedules');
    }
};
