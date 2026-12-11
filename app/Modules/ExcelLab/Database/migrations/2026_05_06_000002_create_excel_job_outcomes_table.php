<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('excel_job_outcomes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('excel_job_id')->constrained()->cascadeOnDelete();

            // 0-based index in the parsed input. The record's content is
            // intentionally NOT persisted — outcomes carry an
            // allow-listed `detail_code` only.
            $table->unsignedInteger('record_index');

            // matched / unmatched / ambiguous / conflict / error
            $table->string('status', 16);

            // Short machine code documenting WHY this outcome — never a
            // free-form message. Example: 'sn_kit_row_mismatch'.
            $table->string('detail_code', 64)->nullable();

            $table->timestamps();

            $table->index(['excel_job_id', 'status']);
            $table->index(['excel_job_id', 'record_index']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('excel_job_outcomes');
    }
};
