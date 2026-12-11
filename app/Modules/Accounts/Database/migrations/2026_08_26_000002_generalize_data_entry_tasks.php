<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The data-entry queue starts holding more than activations.
 *
 * A completed stop, temporary stop or reactivation leaves the site correct and
 * the operational workbook stale, so each of them owes Data Entry the same kind
 * of follow-up an activation already owed. The table was built for exactly one
 * event: `activation_job_id` is NOT NULL and is the unique key, which is right
 * for that event and cannot represent a stop at all.
 *
 * Generalised rather than duplicated. A second task table would mean two
 * queues, two completion services and two things for the web page to read, and
 * the operator would have to know which of them a piece of work landed in.
 *
 * ## Additive, and existing rows keep their meaning
 *
 * `operation` defaults to `new_activation`, so every row already in the table
 * is correctly labelled by the migration itself with no backfill and no
 * guesswork. `activation_job_id` becomes nullable but is not otherwise touched:
 * activation tasks still carry it, still resolve their job, and are still
 * unique on it. A NULL is how a lifecycle task says it has no activation —
 * and because both engines allow many NULLs in a unique index, those rows do
 * not collide with each other on that key.
 *
 * The new pair `(submission_id, operation)` is what makes a lifecycle
 * completion idempotent: pressing إنهاء twice cannot produce two work items.
 * It is the pair rather than the submission alone because one request may
 * legitimately be stopped and later reactivated, and that is two pieces of
 * work.
 *
 * ## The rebuild, and what it actually did
 *
 * Relaxing a NOT NULL column on SQLite is implemented by rebuilding the table,
 * and the sibling migration on `intake_activation_jobs` lost its triggers
 * exactly that way. Measured here rather than assumed: with the restoration
 * below disabled, the three original named indexes survived the rebuild and
 * only the new unique was absent. So `ensureIndexes()` is load-bearing for
 * `ade_task_submission_operation_unique` and defensive for the other three.
 *
 * The defensive half is kept, and it is worth saying why it is not decoration.
 * It costs one `getIndexes()` read, it is what makes this migration correct on
 * an engine whose rebuild is less generous, and it is a guard against a later
 * edit here replacing the `change()` with a drop-and-recreate. What it is NOT
 * is a check that proves anything today: `DataEntryTaskGeneralizationTest`
 * asserts all four by name, and only the fourth of those assertions can
 * currently fail on SQLite.
 */
return new class extends Migration
{
    /** The indexes the table cannot do without, and the columns they cover. */
    private const REQUIRED = [
        'ade_task_status_index' => ['status', 'id'],
        'ade_task_account_index' => ['starlink_account_id', 'status'],
    ];

    public function up(): void
    {
        // Its own statement: on SQLite this rebuilds the table, and adding
        // columns in the same breath would have them rebuilt too.
        Schema::table('activation_data_entry_tasks', function (Blueprint $table): void {
            $table->unsignedBigInteger('activation_job_id')->nullable()->change();
        });

        Schema::table('activation_data_entry_tasks', function (Blueprint $table): void {
            /*
             * Recorded, never inferred. The web page and the Telegram message
             * both need to say which operation a task came from, and stop and
             * temporary stop reach the SAME account status — so the status
             * cannot tell them apart and display text must never be parsed to.
             */
            $table->string('operation', 32)
                ->default('new_activation')
                ->after('starlink_account_id');

            $table->foreignId('submission_id')->nullable()->after('activation_job_id')
                ->constrained('intake_submissions', indexName: 'ade_task_submission_fk')
                ->cascadeOnDelete();
        });

        $this->ensureIndexes();
    }

    public function down(): void
    {
        /*
         * The foreign key goes first, and only MySQL says so.
         *
         * `submission_id` carries both `ade_task_submission_fk` and the
         * `(submission_id, operation)` unique index, and MySQL requires an
         * index on a foreign-key column — so dropping the unique while the
         * constraint still exists is refused outright:
         *
         *     General error: 1553 Cannot drop index
         *     'ade_task_submission_operation_unique': needed in a foreign key
         *     constraint
         *
         * SQLite rebuilds the whole table for a schema change and never
         * noticed, which is exactly how this shipped reversed. Production is
         * MySQL, so the rollback has to be right there.
         */
        Schema::table('activation_data_entry_tasks', function (Blueprint $table): void {
            if ($this->hasForeignKey('ade_task_submission_fk')) {
                $table->dropForeign('ade_task_submission_fk');
            }
        });

        Schema::table('activation_data_entry_tasks', function (Blueprint $table): void {
            if ($this->hasIndex('ade_task_submission_operation_unique')) {
                $table->dropUnique('ade_task_submission_operation_unique');
            }
            $table->dropColumn(['operation', 'submission_id']);
        });

        /*
         * `activation_job_id` is deliberately left nullable.
         *
         * Restoring NOT NULL would fail outright on any lifecycle task written
         * since this ran — those rows have no activation job, and there is
         * nothing truthful to put in the column. A rollback that refuses at
         * that point would leave the table half-reverted, which is worse than
         * a column that permits a NULL nothing now writes.
         */
    }

    private function ensureIndexes(): void
    {
        Schema::table('activation_data_entry_tasks', function (Blueprint $table): void {
            if (! $this->hasIndex('ade_task_job_unique')) {
                $table->unique('activation_job_id', 'ade_task_job_unique');
            }
            foreach (self::REQUIRED as $name => $columns) {
                if (! $this->hasIndex($name)) {
                    $table->index($columns, $name);
                }
            }
            if (! $this->hasIndex('ade_task_submission_operation_unique')) {
                $table->unique(['submission_id', 'operation'], 'ade_task_submission_operation_unique');
            }
        });
    }

    private function hasForeignKey(string $name): bool
    {
        foreach (Schema::getForeignKeys('activation_data_entry_tasks') as $key) {
            if (strcasecmp((string) ($key['name'] ?? ''), $name) === 0) {
                return true;
            }
        }

        return false;
    }

    private function hasIndex(string $name): bool
    {
        foreach (Schema::getIndexes('activation_data_entry_tasks') as $index) {
            if (strcasecmp((string) ($index['name'] ?? ''), $name) === 0) {
                return true;
            }
        }

        return false;
    }
};
