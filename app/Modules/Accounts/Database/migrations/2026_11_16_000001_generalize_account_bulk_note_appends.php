<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The record of an applied bulk notes append becomes the record of any bulk
 * edit applied under a preview token: the plan joined it (2026-11-15), for the
 * same reason — a retry after a lost answer is the same operation and must
 * not be applied twice, whatever the rows hold by then.
 *
 * Forward only on the data: the rows keep their ids and operation ids, and
 * read `notes` as their operation. Rollback renames the table back and drops
 * the column; a plan record then reads as a notes one, harmlessly — nothing
 * but a retry of its own token ever looks it up.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::rename('account_bulk_note_appends', 'account_bulk_applications');
        Schema::table('account_bulk_applications', function (Blueprint $table): void {
            $table->string('operation', 32)->default('notes');
        });
    }

    public function down(): void
    {
        Schema::table('account_bulk_applications', function (Blueprint $table): void {
            $table->dropColumn('operation');
        });
        Schema::rename('account_bulk_applications', 'account_bulk_note_appends');
    }
};
