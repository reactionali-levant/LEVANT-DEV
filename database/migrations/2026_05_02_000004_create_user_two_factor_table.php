<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per user with 2FA configured. The TOTP secret is encrypted at
 * rest via Laravel's Crypt facade (handled in the model casts), so a
 * dump of the DB never reveals raw secrets even if APP_KEY rotates and
 * the rows become un-decryptable (they read as null and the user is
 * forced to re-enroll).
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('user_two_factor', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained('users')->cascadeOnDelete();

            // Encrypted TOTP secret. Stored as TEXT because Laravel's Crypt
            // payload is base64 + JSON wrapper.
            $table->text('secret_encrypted');

            $table->timestamp('confirmed_at')->nullable();
            $table->timestamp('last_verified_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_two_factor');
    }
};
