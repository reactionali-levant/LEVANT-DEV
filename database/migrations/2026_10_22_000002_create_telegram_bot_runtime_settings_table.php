<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Settings an administrator changes for a Telegram bot while it runs, keyed by
 * the bot's name (`BotMaintenanceGuard::BOT_*`) — today one: maintenance
 * (2026-10-22).
 *
 * Read on every webhook update, so a change takes effect on the next message
 * with no `.env` edit, config clear, restart or deploy. It can only switch
 * maintenance ON: the server's own maintenance variables stay an independent
 * emergency switch, and maintenance is in force while EITHER says so
 * (`BotMaintenanceGuard::isEnabledFor()`).
 *
 * Platform infrastructure: no module's table is referenced, so the guard stays
 * generic. Who changed it last is kept beside it; every change is audited.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('telegram_bot_runtime_settings', function (Blueprint $table): void {
            $table->id();
            $table->string('bot', 64)->unique('telegram_bot_runtime_settings_bot_unique');
            $table->boolean('maintenance_enabled')->default(false);
            $table->timestamp('maintenance_changed_at')->nullable();
            $table->foreignId('maintenance_changed_by_user_id')->nullable()
                ->constrained('users', indexName: 'tbrs_maintenance_changed_by_fk')
                ->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('telegram_bot_runtime_settings');
    }
};
