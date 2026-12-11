<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 2 — preview/confirm window.
 *
 * The preview window is intentionally shorter than the output TTL: a
 * user is expected to read the diff and click Confirm within minutes,
 * not days. The pruner watches `preview_expires_at` and transitions
 * stale awaiting_confirm jobs to `failed` with code `preview_expired`.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('excel_jobs', function (Blueprint $table): void {
            $table->timestamp('preview_expires_at')->nullable()->after('preview_path')->index();
            $table->timestamp('preview_expired_at')->nullable()->after('preview_expires_at');
        });
    }

    public function down(): void
    {
        Schema::table('excel_jobs', function (Blueprint $table): void {
            $table->dropColumn(['preview_expires_at', 'preview_expired_at']);
        });
    }
};
