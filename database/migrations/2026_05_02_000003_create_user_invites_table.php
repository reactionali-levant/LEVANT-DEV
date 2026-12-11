<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Single-use invitations for admin-driven onboarding.
 *
 * Only the SHA-256 hash of the token is stored; the plaintext is shown to
 * the inviter once and never persisted. Token TTL is enforced at usage time.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('user_invites', function (Blueprint $table): void {
            $table->id();
            $table->string('email')->unique();
            $table->string('name');
            $table->string('role', 16);                    // admin | employee
            $table->string('token_hash', 64)->unique();    // sha256 of plaintext
            $table->foreignId('invited_by_user_id')->constrained('users')->cascadeOnDelete();
            $table->timestamp('expires_at')->index();
            $table->timestamp('accepted_at')->nullable();
            $table->foreignId('accepted_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_invites');
    }
};
