<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Expand step of the intake-party → classification consolidation.
 *
 * Purely additive: every existing `party_id` / `intake_party_id` column stays
 * exactly where it is, so code that has not been switched over yet keeps
 * working while the backfill runs and while the release is being verified.
 *
 * Phase E.5 already gave `intake_submissions`, `intake_activation_jobs` and
 * `starlink_accounts` a `classification_id`. This adds the five relations that
 * were still owned by the intake party:
 *
 *   classifications.intake_group_id        the Telegram group it routes to
 *   intake_senders.classification_id       which classification a sender files under
 *   intake_party_supervisors.classification_id  who may approve for it
 *   intake_operator_party.classification_id     which operators serve it
 *   intake_relay_threads.classification_id      where relayed messages go
 *
 * The group is modelled as a column on `classifications` rather than as
 * `intake_groups.classification_id`, because the direction that matters is "this
 * classification routes to that group" — the same direction `intake_parties`
 * expressed with its own `group_id`. Several classifications may share a group.
 *
 * Nothing is backfilled here. The data migration is a separate, guarded step
 * that refuses to run when the mapping is ambiguous.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('classifications', 'intake_group_id')) {
            Schema::table('classifications', function (Blueprint $table): void {
                $table->foreignId('intake_group_id')->nullable()->after('is_active')
                    ->constrained('intake_groups')->nullOnDelete();
            });
        }

        $this->addClassification('intake_senders', 'party_id');
        $this->addClassification('intake_party_supervisors', 'intake_party_id');
        $this->addClassification('intake_operator_party', 'intake_party_id');
        $this->addClassification('intake_relay_threads', 'party_id');

        // An operator must not appear twice for the same classification once the
        // pivot is keyed on it. Guarded because the column is nullable until the
        // backfill has run — a partial unique index would reject that.
        if (Schema::hasTable('intake_operator_party')
            && Schema::hasColumn('intake_operator_party', 'classification_id')
            && ! $this->indexExists('intake_operator_party', 'intake_operator_classification_unique')) {
            Schema::table('intake_operator_party', function (Blueprint $table): void {
                $table->unique(['intake_operator_id', 'classification_id'], 'intake_operator_classification_unique');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('intake_operator_party')
            && $this->indexExists('intake_operator_party', 'intake_operator_classification_unique')) {
            Schema::table('intake_operator_party', function (Blueprint $table): void {
                $table->dropUnique('intake_operator_classification_unique');
            });
        }

        // Columns only, never indexes by name: an index built solely on a column
        // being dropped disappears with it, and naming it explicitly fails on
        // MySQL both before the foreign key (still needed by it) and after
        // (already gone). Same lesson as the Phase G migration fix.
        foreach (['intake_senders', 'intake_party_supervisors', 'intake_operator_party', 'intake_relay_threads'] as $table) {
            if (Schema::hasTable($table) && Schema::hasColumn($table, 'classification_id')) {
                Schema::table($table, function (Blueprint $blueprint): void {
                    $blueprint->dropConstrainedForeignId('classification_id');
                });
            }
        }

        if (Schema::hasColumn('classifications', 'intake_group_id')) {
            Schema::table('classifications', function (Blueprint $table): void {
                $table->dropConstrainedForeignId('intake_group_id');
            });
        }
    }

    /** Adds a nullable classification FK next to the party column it will replace. */
    private function addClassification(string $table, string $after): void
    {
        if (! Schema::hasTable($table) || Schema::hasColumn($table, 'classification_id')) {
            return;
        }

        Schema::table($table, function (Blueprint $blueprint) use ($table, $after): void {
            $column = $blueprint->foreignId('classification_id')->nullable();
            if (Schema::hasColumn($table, $after)) {
                $column->after($after);
            }
            $column->constrained('classifications')->nullOnDelete();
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
