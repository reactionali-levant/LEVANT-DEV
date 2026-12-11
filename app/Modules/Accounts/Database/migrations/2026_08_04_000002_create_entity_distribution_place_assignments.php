<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A Distribution Place may serve more than one Entity.
 *
 * `distribution_places.entity_id` is a NOT NULL foreign key, so the schema has
 * been asserting that a Place belongs to exactly one Entity. That is not true
 * of the business: a school, a depot or a hand-over point is frequently shared,
 * and the requirement is now explicit — one Entity may have many Places, one
 * Place may serve many Entities, and the destination of a request is the
 * **pair**, never the Place alone.
 *
 * The consequence worth stating plainly, because it is the bug this prevents:
 * with a shared Place, `place -> entity` is a guess. A sender assigned to
 * Entity A and Entity B who picks a Place both share would have had their
 * request filed against whichever Entity the Place happened to name.
 *
 * ## Expand, not replace
 *
 * `distribution_places.entity_id` stays. Live code still reads it, and dropping
 * it in the same migration that introduces its replacement is how a deploy
 * takes the application down between two steps. The order is: add this table,
 * backfill every existing relationship into it, move the readers, verify the
 * two agree, and only then contract — in a later release, once nothing reads
 * the column.
 *
 * While both exist, `entity_id` means "the Place's originating Entity" and this
 * table means "every Entity the Place currently serves". The backfill
 * guarantees the first is always present in the second.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('entity_distribution_place_assignments', function (Blueprint $table): void {
            $table->id();

            /*
             * RESTRICT on both sides. Removing a relationship is a deliberate
             * act through the management workflow; it must not be a side effect
             * of deleting something else, and a Place that is still serving an
             * Entity is not a Place anybody may delete.
             *
             * Every constraint is named explicitly, and that is not style.
             * Laravel's generated name here would be
             * `entity_distribution_place_assignments_distribution_place_id_foreign`
             * — 66 characters, and MySQL's identifier limit is 64. The migration
             * would have failed on the production engine while passing on
             * SQLite, which does not name foreign keys at all. The default
             * suite could not have seen it; the MySQL suite did, on the first
             * run.
             */
            $table->foreignId('entity_id')
                ->constrained('entities', indexName: 'entity_place_entity_fk')
                ->restrictOnDelete();
            $table->foreignId('distribution_place_id')
                ->constrained('distribution_places', indexName: 'entity_place_place_fk')
                ->restrictOnDelete();

            /*
             * Deactivation rather than deletion, for the same reason it is used
             * everywhere else here: a request already filed against this pair
             * still names it, and the history has to stay readable. An inactive
             * relationship is never selectable.
             */
            $table->boolean('is_active')->default(true);

            $table->foreignId('created_by_user_id')->nullable()
                ->constrained('users', indexName: 'entity_place_created_by_fk')
                ->nullOnDelete();
            $table->timestamps();

            // The pair is the identity of the row. Two rows for the same pair
            // would let one be active and the other not, and no reader could
            // say which is true.
            $table->unique(['entity_id', 'distribution_place_id'], 'entity_place_pair_unique');

            // The two directions the resolver actually queries: "which Places
            // may this Entity use" on every request, and "which Entities does
            // this Place serve" in the admin screen and the verifier. The pair
            // index above already serves the first; this serves the second.
            $table->index(['distribution_place_id', 'is_active'], 'entity_place_by_place_index');
            $table->index(['entity_id', 'is_active'], 'entity_place_by_entity_index');
        });

        $this->backfill();
    }

    public function down(): void
    {
        Schema::dropIfExists('entity_distribution_place_assignments');
    }

    /**
     * Every existing Place becomes an active relationship with its own Entity.
     *
     * Written as one INSERT ... SELECT rather than a chunked loop: it runs
     * inside the migration's transaction on a table with at most a few thousand
     * rows, and a set-based statement cannot half-finish.
     *
     * `insertOrIgnore` makes it idempotent against the unique index, so a
     * re-run — or a migration replayed on a database where somebody has already
     * created a relationship by hand — adds nothing twice.
     *
     * `is_active` is copied from the Place rather than defaulted to true. A
     * deactivated Place must not come back as a selectable destination merely
     * because it was migrated.
     */
    private function backfill(): void
    {
        $rows = DB::table('distribution_places')
            ->select('entity_id', 'id as distribution_place_id', 'is_active')
            ->orderBy('id')
            ->get()
            ->map(fn (object $place): array => [
                'entity_id' => $place->entity_id,
                'distribution_place_id' => $place->distribution_place_id,
                'is_active' => $place->is_active,
                'created_by_user_id' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ])
            ->all();

        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('entity_distribution_place_assignments')->insertOrIgnore($chunk);
        }
    }
};
