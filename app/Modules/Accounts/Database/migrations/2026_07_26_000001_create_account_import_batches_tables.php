<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Import batches for the unified account table, and the per-row journal that
 * makes a completed import reversible.
 *
 * Replace All is the reason the journal exists: "this file is the whole
 * dataset" is a destructive instruction, so every row the import touches
 * records what it looked like beforehand. Rollback replays that journal.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('account_import_batches', function (Blueprint $table): void {
            $table->id();
            $table->char('reference', 40)->unique();
            $table->string('mode', 16);
            $table->string('storage_key', 190);
            $table->char('file_hash', 64);
            $table->string('original_filename', 190);
            $table->foreignId('actor_user_id')->constrained('users')->cascadeOnDelete();

            $table->string('status', 16)->default('pending')->index();
            $table->json('summary');
            $table->json('result_summary')->nullable();
            $table->json('source_row_sequence')->nullable();

            $table->unsignedInteger('last_completed_chunk')->default(0);
            $table->unsignedInteger('inserted_count')->default(0);
            $table->unsignedInteger('updated_count')->default(0);
            $table->unsignedInteger('skipped_count')->default(0);
            $table->unsignedInteger('archived_count')->default(0);
            $table->unsignedInteger('deleted_count')->default(0);
            $table->unsignedInteger('error_count')->default(0);

            $table->timestamp('processing_started_at')->nullable();
            $table->foreignId('processing_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->char('processing_claim_id', 32)->nullable();

            $table->timestamp('expires_at')->index();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->string('failure_code', 64)->nullable();

            // Rollback stays available for a configurable window after success.
            $table->timestamp('rollback_expires_at')->nullable()->index();
            $table->timestamp('rolled_back_at')->nullable();
            $table->foreignId('rolled_back_by_user_id')->nullable()->constrained('users')->nullOnDelete();

            $table->timestamps();

            $table->index(['actor_user_id', 'created_at']);
        });

        Schema::create('account_import_journal', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('batch_id')->constrained('account_import_batches')->cascadeOnDelete();
            $table->string('account_number', 32);
            $table->unsignedBigInteger('starlink_account_id')->nullable();
            $table->string('operation', 16);
            // Only the columns this import actually changed, with their prior
            // values. Reversing is therefore a targeted restore, not a
            // whole-row overwrite that would clobber concurrent edits.
            $table->json('previous_state')->nullable();
            $table->timestamps();

            $table->index(['batch_id', 'id']);
            $table->index('account_number');
        });

        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE account_import_batches ADD CONSTRAINT account_import_mode_chk CHECK (mode IN ('insert_only','upsert','replace_all'))");
            DB::statement("ALTER TABLE account_import_journal ADD CONSTRAINT account_import_operation_chk CHECK (operation IN ('inserted','updated','archived','deleted'))");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('account_import_journal');
        Schema::dropIfExists('account_import_batches');
    }
};
