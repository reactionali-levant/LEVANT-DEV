<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('starlink_accounts', function (Blueprint $table): void {
            $table->id();
            $table->string('account_number')->unique();
            $table->string('type')->nullable()->index();
            $table->string('account_name')->nullable()->index();
            $table->string('serial_number')->nullable()->index();
            $table->string('kit_number')->nullable()->index();
            $table->string('ut_number')->nullable()->index();
            $table->string('acc_number')->nullable()->index();
            $table->string('service_status')->nullable()->index();
            $table->timestamps();

            $table->index(['service_status', 'type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('starlink_accounts');
    }
};
