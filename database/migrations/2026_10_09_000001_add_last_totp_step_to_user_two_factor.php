<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The 30-second TOTP step a person last signed in with.
 *
 * A code is valid for a window of ±1 step, and nothing remembered which step
 * had been used, so the same six digits worked again for up to a minute and a
 * half — a shoulder-surfed or phished code was a second login. RFC 6238 § 5.2:
 * accept a step only once, and only after the last accepted one.
 *
 * Nullable and additive: a person with no recorded step accepts any valid code
 * once, which is exactly today's behaviour for their next sign-in.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('user_two_factor', function (Blueprint $table): void {
            $table->unsignedBigInteger('last_totp_step')->nullable()->after('last_verified_at');
        });
    }

    public function down(): void
    {
        Schema::table('user_two_factor', function (Blueprint $table): void {
            $table->dropColumn('last_totp_step');
        });
    }
};
