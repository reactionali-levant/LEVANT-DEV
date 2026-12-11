<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Connects Starlink Intake to the structured account hierarchy.
 *
 * `intake_parties` stays exactly what it is — the Telegram routing/ownership
 * party that owns senders, supervisors, operators and groups. It is NOT a
 * classification. The nullable link added here only answers "which
 * classification may this party's senders file requests under", so the bot can
 * scope its hierarchy prompts without inventing a second access system.
 *
 * Submissions and activation jobs gain foreign keys alongside their existing
 * free-text columns. The text stays as an immutable historical snapshot; the
 * foreign keys become the current source of truth. Nothing is dropped here —
 * that is the contract phase's decision, once every reader has moved.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('intake_parties', function (Blueprint $table): void {
            $table->foreignId('classification_id')->nullable()->after('name')
                ->constrained('classifications')->nullOnDelete();
        });

        Schema::table('intake_submissions', function (Blueprint $table): void {
            $table->foreignId('classification_id')->nullable()->after('distribution_place')
                ->constrained('classifications')->nullOnDelete();
            $table->foreignId('entity_id')->nullable()->after('classification_id')
                ->constrained('entities')->nullOnDelete();
            $table->foreignId('distribution_place_id')->nullable()->after('entity_id')
                ->constrained('distribution_places')->nullOnDelete();

            $table->index(['classification_id', 'entity_id'], 'intake_submissions_hierarchy_idx');
        });

        Schema::table('intake_activation_jobs', function (Blueprint $table): void {
            $table->foreignId('classification_id')->nullable()->after('distribution_place')
                ->constrained('classifications')->nullOnDelete();
            $table->foreignId('entity_id')->nullable()->after('classification_id')
                ->constrained('entities')->nullOnDelete();
            $table->foreignId('distribution_place_id')->nullable()->after('entity_id')
                ->constrained('distribution_places')->nullOnDelete();

            $table->index(['classification_id', 'entity_id'], 'intake_jobs_hierarchy_idx');
        });

        $this->restoreActivationJobGuards();
    }

    /**
     * SQLite rebuilds a table when columns are added, and a rebuild silently
     * drops its triggers. `intake_activation_jobs` relies on two BEFORE
     * triggers to enforce the active_slot invariant that MySQL enforces with a
     * CHECK, so they have to be recreated here or the invariant quietly
     * disappears on the test driver.
     */
    private function restoreActivationJobGuards(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            return;
        }

        foreach (['insert', 'update'] as $operation) {
            DB::statement("DROP TRIGGER IF EXISTS intake_activation_jobs_{$operation}_guard");
            DB::statement("CREATE TRIGGER intake_activation_jobs_{$operation}_guard BEFORE ".strtoupper($operation)." ON intake_activation_jobs BEGIN SELECT CASE WHEN (NEW.status IN ('waiting_for_account','pending','awaiting_failure_reason','dispatch_failed') AND (NEW.active_slot IS NULL OR NEW.active_slot <> 1)) OR (NEW.status IN ('activated','failed','cancelled') AND NEW.active_slot IS NOT NULL) OR NEW.status NOT IN ('waiting_for_account','pending','awaiting_failure_reason','dispatch_failed','activated','failed','cancelled') THEN RAISE(ABORT, 'invalid activation active_slot') END; END");
        }
    }

    public function down(): void
    {
        // Only the columns are dropped, never the index by name. Both indexes
        // are composed entirely of these three columns, so each disappears with
        // them — on MySQL because dropping an indexed column drops the index,
        // and on SQLite because the column drop rebuilds the table without it.
        //
        // Naming the index explicitly fails either way round on MySQL: before
        // the foreign keys it is "needed in a foreign key constraint", and after
        // them it no longer exists.
        Schema::table('intake_activation_jobs', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('classification_id');
            $table->dropConstrainedForeignId('entity_id');
            $table->dropConstrainedForeignId('distribution_place_id');
        });

        Schema::table('intake_submissions', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('classification_id');
            $table->dropConstrainedForeignId('entity_id');
            $table->dropConstrainedForeignId('distribution_place_id');
        });

        Schema::table('intake_parties', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('classification_id');
        });

        // The rollback rebuilds the table too, so the guards need restoring
        // again on the way back down.
        $this->restoreActivationJobGuards();
    }
};
