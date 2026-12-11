<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Operators are internal platform employees who manage intake submissions from
 * the bot. Each links one `users` row to one Telegram id (admin-entered).
 * Distinct from `intake_senders` (external people) — a different trust level,
 * so a separate table rather than a flag on senders.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('intake_operators', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained('users')->cascadeOnDelete();
            $table->string('telegram_id', 32)->unique();
            $table->boolean('is_active')->default(true)->index();
            $table->foreignId('added_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('intake_operators');
    }
};
