<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('excel_jobs', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            // nullOnDelete preserves the row for admin audit even if the
            // submitting user is later deleted. Outcomes still cascade
            // when the job row itself is pruned.
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();

            $table->string('format_key', 64);
            $table->string('format_version', 16);

            // queued / parsing / matching / writing / verifying / ready / failed
            // Default 'queued' so a callsite that constructs the row via
            // ::create() (state is OUT of $fillable) inserts cleanly; the
            // service still flips state via forceFill afterward.
            $table->string('state', 16)->default('queued')->index();

            // Identifiers about the input file. The original filename is
            // NEVER persisted — it reliably contains customer identifiers
            // in this domain. We keep a sha256 prefix + size + extension.
            $table->char('input_filename_hash', 64);
            $table->unsignedBigInteger('input_size_bytes');
            $table->string('input_extension', 8);
            // Relative path under storage/app/private/excel-lab. Nulled
            // out once the file is deleted (post-processing or expiry).
            $table->string('input_path', 255)->nullable();
            $table->timestamp('input_retain_until')->nullable()->index();
            $table->timestamp('input_deleted_at')->nullable();

            $table->string('output_path', 255)->nullable();
            $table->unsignedBigInteger('output_size_bytes')->nullable();
            $table->timestamp('output_expires_at')->nullable()->index();
            $table->timestamp('output_expired_at')->nullable();

            $table->string('preview_path', 255)->nullable();

            $table->string('failure_code', 64)->nullable();

            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->unsignedInteger('duration_ms')->nullable();

            $table->unsignedInteger('parsed_count')->default(0);
            $table->unsignedInteger('matched_count')->default(0);
            $table->unsignedInteger('ambiguous_count')->default(0);
            $table->unsignedInteger('conflict_count')->default(0);
            $table->unsignedInteger('error_count')->default(0);

            $table->timestamps();

            $table->index(['user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('excel_jobs');
    }
};
