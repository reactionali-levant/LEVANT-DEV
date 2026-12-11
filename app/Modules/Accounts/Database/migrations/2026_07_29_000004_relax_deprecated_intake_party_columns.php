<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Makes the deprecated intake-party columns optional, and moves the uniqueness
 * rules onto the classification.
 *
 * Three of them were created NOT NULL, back when the intake party was the owner:
 *
 *   intake_party_supervisors.intake_party_id
 *   intake_operator_party.intake_party_id
 *   intake_activation_jobs.intake_party_id
 *
 * After the consolidation the classification owns those rows, and a
 * classification created *after* the merge has no party to point at — so the
 * NOT NULL made the new owner unable to write. Adding a supervisor to a fresh
 * classification failed outright. The columns are dropped in the contract
 * release; until then they are optional history, not a requirement.
 *
 * The supervisor uniqueness rule moves with the ownership: one Telegram id may
 * appear once per classification. The old party-scoped unique index stays for
 * the compatibility window and is dropped with the column.
 *
 * Deliberately no data change here.
 */
return new class extends Migration
{
    /** Tables whose party column was mandatory, with the column name. */
    private const MANDATORY = [
        'intake_party_supervisors' => 'intake_party_id',
        'intake_operator_party' => 'intake_party_id',
        'intake_activation_jobs' => 'intake_party_id',
    ];

    public function up(): void
    {
        foreach (self::MANDATORY as $table => $column) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $column)) {
                continue;
            }

            Schema::table($table, function (Blueprint $blueprint) use ($column): void {
                $blueprint->unsignedBigInteger($column)->nullable()->change();
            });
        }

        // SQLite implements a column change by rebuilding the table, which drops
        // every trigger defined on it. On intake_activation_jobs those triggers
        // ARE the active_slot invariant — the equivalent of MySQL's CHECK — so
        // they have to be put back or the guarantee silently disappears.
        $this->restoreActivationJobGuards();

        $this->addSupervisorUniqueness();
    }

    public function down(): void
    {
        $this->dropSupervisorUniqueness();

        // Restoring NOT NULL is only possible while every row still has a party.
        // A row written by the classification-owned writer legitimately has
        // none, so refuse loudly rather than destroy it to satisfy the old
        // constraint.
        foreach (self::MANDATORY as $table => $column) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $column)) {
                continue;
            }

            $orphans = DB::table($table)->whereNull($column)->count();
            if ($orphans > 0) {
                throw new RuntimeException(
                    "Cannot restore NOT NULL on {$table}.{$column}: {$orphans} row(s) are owned by a "
                    .'classification with no intake party. Reverting would require deleting them.'
                );
            }

            Schema::table($table, function (Blueprint $blueprint) use ($column): void {
                $blueprint->unsignedBigInteger($column)->nullable(false)->change();
            });
        }

        // Reverting rebuilds the table again, so the guards need restoring on the
        // way back down too.
        $this->restoreActivationJobGuards();
    }

    /**
     * Drops the classification uniqueness index.
     *
     * MySQL refuses to drop an index a foreign key relies on, and it picks this
     * one to support the `classification_id` key. So the foreign key comes off
     * first and goes straight back on — after which MySQL creates its own
     * single-column index for it, which is all the key ever needed.
     */
    private function dropSupervisorUniqueness(): void
    {
        if (! Schema::hasTable('intake_party_supervisors')
            || ! $this->indexExists('intake_party_supervisors', 'intake_supervisor_classification_unique')) {
            return;
        }

        $isMysql = DB::getDriverName() === 'mysql';

        if ($isMysql) {
            Schema::table('intake_party_supervisors', function (Blueprint $table): void {
                $table->dropForeign(['classification_id']);
            });
        }

        Schema::table('intake_party_supervisors', function (Blueprint $table): void {
            $table->dropUnique('intake_supervisor_classification_unique');
        });

        if ($isMysql) {
            Schema::table('intake_party_supervisors', function (Blueprint $table): void {
                $table->foreign('classification_id')->references('id')->on('classifications')->nullOnDelete();
            });
        }
    }

    /**
     * Recreates the SQLite active_slot guards on intake_activation_jobs.
     *
     * Identical to the definition in the migration that created the table
     * (2026_07_15_000040). Dropped first because a rebuild does not always take
     * the trigger with it — dropping an absent trigger is a no-op either way.
     */
    private function restoreActivationJobGuards(): void
    {
        if (DB::getDriverName() !== 'sqlite' || ! Schema::hasTable('intake_activation_jobs')) {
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

    /**
     * One Telegram id per classification. Refuses rather than silently skipping:
     * a missing uniqueness rule is exactly the kind of thing that is discovered
     * two months later as duplicate approval messages.
     */
    private function addSupervisorUniqueness(): void
    {
        if (! Schema::hasTable('intake_party_supervisors')
            || ! Schema::hasColumn('intake_party_supervisors', 'classification_id')
            || $this->indexExists('intake_party_supervisors', 'intake_supervisor_classification_unique')) {
            return;
        }

        $duplicates = DB::table('intake_party_supervisors')
            ->select('classification_id', 'telegram_id')
            ->whereNotNull('classification_id')
            ->groupBy('classification_id', 'telegram_id')
            ->havingRaw('COUNT(*) > 1')
            ->count();

        if ($duplicates > 0) {
            throw new RuntimeException(
                "Cannot add intake_supervisor_classification_unique: {$duplicates} (classification, telegram_id) "
                .'pair(s) already appear more than once. Two intake parties that mapped to the same '
                .'classification each named the same supervisor. Deactivate the redundant row first.'
            );
        }

        Schema::table('intake_party_supervisors', function (Blueprint $table): void {
            $table->unique(['classification_id', 'telegram_id'], 'intake_supervisor_classification_unique');
        });
    }

    private function indexExists(string $table, string $index): bool
    {
        foreach (Schema::getIndexes($table) as $existing) {
            if (($existing['name'] ?? null) === $index) {
                return true;
            }
        }

        return false;
    }
};
