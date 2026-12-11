<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * An activation attempt may record no «الجهة الفرعية».
 *
 * `intake_activation_jobs.distribution_place` — the attempt's snapshot of the
 * Place name — was created NOT NULL, back when every New Activation had to
 * name a Distribution Place. The owner ruled on 2026-10-20 that the Entity is
 * the lowest mandatory level of a destination and a Place is optional
 * metadata: a New Activation for a branch with no Place is filed, approved and
 * completed without one. Its attempt then has no Place name to snapshot, and
 * writing an empty string or an invented name to satisfy the constraint would
 * be a stand-in record pretending to be a fact. So the column becomes nullable.
 *
 * Deliberately no data change. Every existing attempt keeps the name it was
 * written with; `distribution_place_id` was nullable from the start.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('intake_activation_jobs', function (Blueprint $table): void {
            $table->string('distribution_place', 160)->nullable()->change();
        });

        // SQLite changes a column by rebuilding the table, which drops every
        // trigger on it — and on this table the triggers ARE the active_slot
        // invariant MySQL holds with a CHECK.
        $this->restoreActivationJobGuards();
    }

    public function down(): void
    {
        // NOT NULL can come back only while every attempt still names a Place.
        // One filed without a Place legitimately has none; refuse loudly rather
        // than invent a name to satisfy the old constraint.
        $placeless = DB::table('intake_activation_jobs')->whereNull('distribution_place')->count();
        if ($placeless > 0) {
            throw new RuntimeException(
                "Cannot restore NOT NULL on intake_activation_jobs.distribution_place: {$placeless} attempt(s) "
                .'were filed without a Distribution Place. Reverting would require inventing one.'
            );
        }

        Schema::table('intake_activation_jobs', function (Blueprint $table): void {
            $table->string('distribution_place', 160)->nullable(false)->change();
        });

        $this->restoreActivationJobGuards();
    }

    /**
     * Recreates the SQLite active_slot guards on intake_activation_jobs.
     *
     * Identical to the definition in the migration that created the table
     * (2026_07_15_000040) and to every later restore of it. Dropped first
     * because a rebuild does not always take the trigger with it — dropping an
     * absent trigger is a no-op either way.
     */
    private function restoreActivationJobGuards(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            return;
        }

        foreach (['insert', 'update'] as $operation) {
            DB::statement("DROP TRIGGER IF EXISTS intake_activation_jobs_{$operation}_guard");
            DB::statement(
                "CREATE TRIGGER intake_activation_jobs_{$operation}_guard BEFORE ".strtoupper($operation)
                ." ON intake_activation_jobs BEGIN SELECT CASE WHEN (NEW.status IN ('waiting_for_account',"
                ."'pending','awaiting_failure_reason','dispatch_failed') AND (NEW.active_slot IS NULL OR "
                ."NEW.active_slot <> 1)) OR (NEW.status IN ('activated','failed','cancelled') AND "
                .'NEW.active_slot IS NOT NULL) OR NEW.status NOT IN (\'waiting_for_account\','
                ."'pending','awaiting_failure_reason','dispatch_failed','activated','failed','cancelled') "
                ."THEN RAISE(ABORT, 'invalid activation active_slot') END; END"
            );
        }
    }
};
