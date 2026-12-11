<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Short-lived pairing codes for binding a Chrome extension install to a
 * specific user.
 *
 * The plaintext code is shown to the user once on the dashboard and never
 * persisted — only its SHA-256 hash goes here. Single-use is enforced via
 * `consumed_at`; we don't delete the row so the audit trail survives.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('pairing_codes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('code_hash', 64)->unique();      // sha256 hex
            $table->string('label', 64)->nullable();        // e.g. "Chrome on macbook"
            $table->timestamp('expires_at')->index();
            $table->timestamp('consumed_at')->nullable();
            $table->foreignId('consumed_by_token_id')->nullable();   // personal_access_tokens.id
            $table->string('consumed_ip', 45)->nullable();
            $table->timestamps();

            $table->index(['user_id', 'consumed_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pairing_codes');
    }
};
