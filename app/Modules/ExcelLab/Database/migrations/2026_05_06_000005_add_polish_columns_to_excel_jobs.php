<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Polish pass:
 *   - superseded_count: number of overwrite entries collapsed because a
 *     later record targeted the same cell. Surfaces "silent last-write-
 *     wins" so the user can see when their TXT carried duplicate
 *     records resolving to the same workbook row.
 *   - unverified_output_path: relative path to *__UNVERIFIED.xlsx after
 *     a verify_failed. Admin-only download endpoint streams it for
 *     debugging; cleaned by the pruner on the same TTL as the regular
 *     output.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('excel_jobs', function (Blueprint $table): void {
            $table->unsignedInteger('superseded_count')->default(0)->after('error_count');
            $table->string('unverified_output_path', 255)->nullable()->after('output_expired_at');
        });
    }

    public function down(): void
    {
        Schema::table('excel_jobs', function (Blueprint $table): void {
            $table->dropColumn(['superseded_count', 'unverified_output_path']);
        });
    }
};
