<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Per-user allow-list for Starlink mailbox access.
 *
 * Replaces the legacy users.allowed_aliases JSON column at the call sites
 * for new admin UI flows. We keep the JSON column for backwards
 * compatibility — the User::canAccessAccount() helper now consults BOTH
 * sources (so existing in-flight installs don't lose their grants), and
 * the new admin UI writes only to this table.
 *
 *   pattern    — exact email OR wildcard pattern (foo*@example.test).
 *                Validation lives in StarlinkAccountAccessService.
 *   pattern_lc — lowercased copy used for lookups; cheap to index.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('user_starlink_accounts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('pattern', 255);
            $table->string('pattern_lc', 255)->index();
            $table->boolean('is_wildcard')->default(false);
            $table->foreignId('granted_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('granted_ip', 45)->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'pattern_lc']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_starlink_accounts');
    }
};
