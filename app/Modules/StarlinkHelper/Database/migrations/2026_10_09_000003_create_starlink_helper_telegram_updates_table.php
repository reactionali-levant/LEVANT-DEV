<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The mail-code bot's processed update ids.
 *
 * A re-delivered update used to scan the mailbox again and send the code a
 * second time. A unique insert makes "each update once" a database guarantee;
 * the table is this bot's alone (the bots share nothing).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('starlink_helper_telegram_updates', function (Blueprint $table): void {
            $table->id();
            $table->string('update_id', 32)->unique();
            $table->timestamp('processed_at');
            $table->index('processed_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('starlink_helper_telegram_updates');
    }
};
