<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Storage for the account-lookup bot: processed update ids and pending
 * selections.
 *
 * Both are namespaced to this bot. The intake bot has its own conversation
 * table and no dedup table at all; sharing either would mean one bot's traffic
 * could evict or collide with the other's.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Telegram retries a webhook it thinks failed, and a retry carries the
        // same update_id. Claiming the id here — a unique insert — is what makes
        // "process each update once" a database guarantee rather than a hope.
        Schema::create('telegram_lookup_updates', function (Blueprint $table): void {
            $table->id();
            $table->string('update_id', 32)->unique();
            $table->timestamp('processed_at');
            $table->index('processed_at'); // pruning
        });

        // A pending "several accounts matched, choose one" list.
        //
        // Only account IDS are stored, never a copy of the account data: when
        // the user answers, the chosen row is re-fetched through the scoped
        // query, so a grant revoked in between takes effect on the answer and
        // not merely on the next search.
        Schema::create('telegram_lookup_conversations', function (Blueprint $table): void {
            $table->id();
            $table->string('chat_id', 32)->unique();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('query', 128);
            $table->json('account_ids');
            $table->unsignedSmallInteger('page')->default(0);
            $table->timestamp('expires_at')->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('telegram_lookup_conversations');
        Schema::dropIfExists('telegram_lookup_updates');
    }
};
