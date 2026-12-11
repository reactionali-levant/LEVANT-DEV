<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 1 schema extension. inventory-update-v1 (and every later
 * workbook-aware format) needs TWO uploaded files: the TXT input plus
 * a reference XLSX against which records are matched and into which
 * J..AL columns are written. Same retention/redaction rules as the
 * primary input — sensitive identifiers stay in cells, never on the
 * audit/metadata trail.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('excel_jobs', function (Blueprint $table): void {
            $table->char('reference_filename_hash', 64)->nullable()->after('input_deleted_at');
            $table->unsignedBigInteger('reference_size_bytes')->nullable()->after('reference_filename_hash');
            $table->string('reference_extension', 8)->nullable()->after('reference_size_bytes');
            $table->string('reference_path', 255)->nullable()->after('reference_extension');
            $table->timestamp('reference_deleted_at')->nullable()->after('reference_path');
        });
    }

    public function down(): void
    {
        Schema::table('excel_jobs', function (Blueprint $table): void {
            $table->dropColumn([
                'reference_filename_hash',
                'reference_size_bytes',
                'reference_extension',
                'reference_path',
                'reference_deleted_at',
            ]);
        });
    }
};
