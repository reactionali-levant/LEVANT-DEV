<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Per-extension help links — admin-curated URLs (install guide,
 * update guide, YouTube walkthroughs, etc.) shown to employees on
 * the Extensions Hub card for that extension.
 *
 * JSON column rather than a separate table because the volume per
 * extension is small (5–10 links at most), the data is opaque to
 * SQL queries, and the admin UI saves the whole array atomically.
 *
 * Stored shape:
 *   [
 *     { "title": "كيف أُثبّت الإضافة", "url": "https://youtu.be/..." },
 *     { "title": "كيف أحدّث النسخة",   "url": "https://docs.example.com/..." }
 *   ]
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('browser_extensions', function (Blueprint $table): void {
            $table->json('help_links')->nullable()->after('install_instructions');
        });
    }

    public function down(): void
    {
        Schema::table('browser_extensions', function (Blueprint $table): void {
            $table->dropColumn('help_links');
        });
    }
};
