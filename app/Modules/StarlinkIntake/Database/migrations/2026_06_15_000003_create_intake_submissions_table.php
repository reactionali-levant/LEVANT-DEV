<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('intake_submissions', function (Blueprint $table): void {
            $table->id();
            $table->string('command', 32)->index();
            $table->string('identifier_type', 8);          // ut | serial
            $table->string('identifier_value');
            $table->string('holder_name');
            $table->string('device_type', 16);             // mini | standard
            $table->string('sender_telegram_id', 32)->index();
            $table->string('sender_label')->nullable();
            $table->string('status', 16)->default('pending')->index(); // pending|activated|not_activated
            $table->text('note')->nullable();
            $table->foreignId('status_updated_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('status_updated_at')->nullable();
            $table->timestamp('forwarded_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('intake_submissions');
    }
};
