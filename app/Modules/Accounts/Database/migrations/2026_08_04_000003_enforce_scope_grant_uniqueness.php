<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A scope grant can no longer be written twice.
 *
 * `user_scope_grant_unique` covers
 * `(user_id, classification_id, entity_id, distribution_place_id)` and exactly
 * one of the last three is ever set — so every row carries two NULLs, and SQL
 * treats NULLs as distinct inside a unique index. The constraint has therefore
 * never prevented anything: the same user could hold the identical grant any
 * number of times and no database would object.
 *
 * It did not matter while a second grant was rejected one layer up as a
 * duplicate assignment. A sender may now hold several Entities legitimately,
 * so that rejection is gone and the real duplicates are free to accumulate —
 * showing up later as a doubled code in a Telegram prompt, a wrong count on
 * the assignment screen, a delete that removes one of two identical rows, and
 * two audit entries for one act.
 *
 * Deduplicating in the reader was the first fix and the supervising engineer
 * was right to reject it: it hides the rows rather than preventing them, and
 * it does nothing about two concurrent writes.
 *
 * ## `scope_key`
 *
 * One non-null string per row — `c:12`, `e:34`, `p:56` — so the uniqueness can
 * be expressed as `(user_id, scope_key)` with no NULL in it. A generated column
 * would be tidier and is not portable across the two drivers this project runs
 * on, so it is a plain column maintained by the model, and this migration
 * backfills it.
 *
 * ## Order matters
 *
 * The duplicates have to go before the index can exist, and they are removed
 * oldest-wins: the surviving row keeps the original `granted_at`, `granted_by`
 * and id, so anything referencing a grant still resolves and the history reads
 * as one act rather than as a deletion and a re-grant. Every removal is written
 * to `audit_events` — a migration that silently deletes rows from an
 * authorisation table is not something anybody should have to reconstruct from
 * a diff.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('user_scope_grants', function (Blueprint $table): void {
            $table->string('scope_key', 32)->nullable()->after('user_id');
        });

        $this->backfillScopeKeys();
        $this->removeDuplicates();

        Schema::table('user_scope_grants', function (Blueprint $table): void {
            $table->unique(['user_id', 'scope_key'], 'user_scope_grant_key_unique');
        });

        // NOT NULL only after every row has one. On SQLite this rebuilds the
        // table, which is why it is the last step rather than part of the add.
        Schema::table('user_scope_grants', function (Blueprint $table): void {
            $table->string('scope_key', 32)->nullable(false)->change();
        });
    }

    public function down(): void
    {
        Schema::table('user_scope_grants', function (Blueprint $table): void {
            $table->dropUnique('user_scope_grant_key_unique');
            $table->dropColumn('scope_key');
        });
    }

    /**
     * `c:` classification, `e:` entity, `p:` distribution place.
     *
     * ## `||` is not concatenation on MySQL
     *
     * The first version of this built the key with `'e:' || entity_id`, which
     * is correct on SQLite and silently catastrophic on MySQL: without
     * `PIPES_AS_CONCAT` in `sql_mode`, `||` is logical OR, so every row would
     * have been given the key `'1'`. Every grant a user held would then have
     * looked like a duplicate of every other, and `removeDuplicates()` below
     * would have deleted all but the oldest — a migration that quietly revokes
     * most of the platform's authorisations and records the removals as routine
     * cleanup.
     *
     * The default test suite runs on SQLite and could not have caught it. The
     * MySQL suite is where it surfaced, which is the argument for having one.
     *
     * `CONCAT` is not portable either — SQLite has no such function — so the
     * expression is chosen from the driver rather than assumed.
     */
    private function backfillScopeKeys(): void
    {
        $driver = DB::connection()->getDriverName();

        foreach ([
            'classification_id' => 'c',
            'entity_id' => 'e',
            'distribution_place_id' => 'p',
        ] as $column => $prefix) {
            $expression = $driver === 'mysql' || $driver === 'mariadb'
                ? "CONCAT('{$prefix}:', {$column})"
                : "'{$prefix}:' || {$column}";

            DB::table('user_scope_grants')
                ->whereNull('scope_key')
                ->whereNotNull($column)
                ->update(['scope_key' => DB::raw($expression)]);
        }

        // A row with none of the three set violates the invariant the table was
        // created with. It cannot be given a key, and leaving it would fail the
        // NOT NULL below with an error naming the column rather than the cause.
        $orphans = DB::table('user_scope_grants')->whereNull('scope_key')->count();
        if ($orphans > 0) {
            throw new RuntimeException(
                "Cannot enforce scope grant uniqueness: {$orphans} row(s) name no classification, entity or "
                .'distribution place. Those rows grant nothing and must be inspected before this runs.'
            );
        }
    }

    /**
     * Oldest wins, and every removal is recorded.
     *
     * Grouped in PHP rather than with a window function, because the estate is
     * small and `ROW_NUMBER() OVER` is not available on every version this has
     * to run against.
     */
    private function removeDuplicates(): void
    {
        $groups = DB::table('user_scope_grants')
            ->select('user_id', 'scope_key', DB::raw('COUNT(*) as total'), DB::raw('MIN(id) as keep_id'))
            ->groupBy('user_id', 'scope_key')
            ->having('total', '>', 1)
            ->get();

        foreach ($groups as $group) {
            $removed = DB::table('user_scope_grants')
                ->where('user_id', $group->user_id)
                ->where('scope_key', $group->scope_key)
                ->where('id', '!=', $group->keep_id)
                ->pluck('id')
                ->all();

            if ($removed === []) {
                continue;
            }

            DB::table('user_scope_grants')->whereIn('id', $removed)->delete();

            DB::table('audit_events')->insert([
                'occurred_at' => now(),
                'actor_user_id' => null,
                'module' => 'accounts',
                'action' => 'scope_grant.duplicate_removed',
                'result' => 'success',
                'target_type' => 'user',
                'target_id' => (string) $group->user_id,
                'metadata' => json_encode([
                    'scope_key' => $group->scope_key,
                    'kept_grant_id' => (int) $group->keep_id,
                    'removed_grant_ids' => $removed,
                    // Named so a reader of the trail knows this was a schema
                    // repair and not somebody revoking access.
                    'reason' => 'duplicate_scope_grant_cleanup',
                ], JSON_UNESCAPED_UNICODE),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }
};
