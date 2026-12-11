<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The intake bot's processed update ids.
 *
 * Telegram re-delivers an update it believes failed — a slow answer is enough —
 * and the re-delivery carries the same update_id. Without a claim the intake bot
 * processed it again: a relay reply reached the customer twice, a wizard answer
 * advanced the next step with the same words. A unique insert makes "each
 * update once" a database guarantee. This bot's own table: the lookup bot's
 * ids come from a different bot and are an independent sequence.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('intake_telegram_updates', function (Blueprint $table): void {
            $table->id();
            $table->string('update_id', 32)->unique();
            $table->timestamp('processed_at');
            $table->index('processed_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('intake_telegram_updates');
    }
};
