<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('intake_announcements', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('created_by_user_id')->constrained('users')->cascadeOnDelete();
            $table->text('text');
            $table->string('status', 32)->default('draft')->index();
            $table->unsignedInteger('total_recipients')->default(0);
            $table->unsignedInteger('success_count')->default(0);
            $table->unsignedInteger('failed_count')->default(0);
            $table->timestamps();
            $table->timestamp('sent_at')->nullable();
        });

        Schema::create('intake_announcement_deliveries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('announcement_id')->constrained('intake_announcements')->cascadeOnDelete();
            $table->string('recipient_type', 32);
            $table->unsignedBigInteger('recipient_id')->nullable();
            $table->string('telegram_id', 32);
            $table->string('status', 32)->default('pending')->index();
            $table->unsignedBigInteger('telegram_message_id')->nullable();
            $table->string('error_code', 64)->nullable();
            $table->text('error_description')->nullable();
            $table->timestamp('attempted_at')->nullable();
            $table->timestamps();

            $table->unique(['announcement_id', 'recipient_type', 'recipient_id'], 'intake_announcement_delivery_recipient_unique');
            $table->index(['announcement_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('intake_announcement_deliveries');
        Schema::dropIfExists('intake_announcements');
    }
};
