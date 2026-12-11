<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per applied bulk notes append, keyed by its preview's operation id
 * (AccountBulkNotesBasis). A retry of the same preview finds it and writes
 * nothing, whatever the notes hold by then — a later edit that restored them
 * is not undone. Rows are transient: a preview's token expires after a day,
 * and `model:prune` removes rows older than two (AccountBulkNoteAppend).
 *
 * Rollback drops the table: nothing else reads it, and a token still alive
 * at that moment is checked by the notes alone again, as before this table.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('account_bulk_note_appends', function (Blueprint $table): void {
            $table->id();
            // Unique: the same operation is recorded once, whatever raced it.
            $table->char('operation_id', 32)->unique();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->unsignedSmallInteger('selected');
            $table->unsignedSmallInteger('changed');
            $table->timestamp('applied_at')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('account_bulk_note_appends');
    }
};
