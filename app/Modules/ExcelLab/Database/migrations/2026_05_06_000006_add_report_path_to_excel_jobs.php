<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * workbook-inspect-v1 produces a JSON inspection report instead of an
 * XLSX output. Persisted at storage/app/private/excel-lab/<uuid>/inspection/report.json
 * and tracked here. Same TTL semantics as `output_path` (uses
 * `output_expires_at` to gate visibility), so the existing pruner
 * sweeps it on the same schedule.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('excel_jobs', function (Blueprint $table): void {
            $table->string('report_path', 255)->nullable()->after('preview_path');
        });
    }

    public function down(): void
    {
        Schema::table('excel_jobs', function (Blueprint $table): void {
            $table->dropColumn('report_path');
        });
    }
};
