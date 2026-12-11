<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Platform-wide help links shown on /extensions, above the extension
 * cards. Replaces the per-extension `help_links` JSON column in role:
 * the surface is now page-level, not per-extension. (The per-extension
 * column is left in place but no longer surfaced — cheap rollback
 * path; `extensions` remains intact.)
 *
 * Storage shape: one row per link.
 *   id           — bigint, primary key
 *   title        — short display label, ≤ 120 chars
 *   url          — full URL, ≤ 2048 chars
 *   sort_order   — ascending integer for stable ordering on the hub
 *   created_by_user_id / updated_by_user_id — admin attribution for audit
 *
 * URL format is enforced by the Form Request layer (https only); the
 * column itself is just text so a future scheme change is non-breaking.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('platform_help_links', function (Blueprint $table): void {
            $table->id();
            $table->string('title', 120);
            $table->string('url', 2048);
            $table->unsignedInteger('sort_order')->default(0)->index();
            $table->foreignId('created_by_user_id')->nullable()
                ->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by_user_id')->nullable()
                ->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_help_links');
    }
};
