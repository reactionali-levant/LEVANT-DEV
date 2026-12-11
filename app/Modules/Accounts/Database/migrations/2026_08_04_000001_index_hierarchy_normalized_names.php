<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Indexes `name_normalized` on `entities` and `distribution_places`.
 *
 * ## Why the existing uniques do not cover this
 *
 * `entities_parent_name_unique` is `(classification_id, name_normalized)` and
 * `places_parent_name_unique` is `(entity_id, name_normalized)` — parent first.
 * They serve "is this name taken under this parent", which is what they exist for.
 *
 * Smart Import's hierarchy priming asks a different question: "which records carry
 * any of these 200 normalised names", across parents it does not know yet — the
 * parent is the *outcome* of resolution, so it cannot be a predicate. A composite
 * index whose leading column is the parent cannot serve that, so MySQL scans.
 *
 * Query rewriting cannot avoid it. Adding a parent filter would mean resolving the
 * parent first, one row at a time, which is precisely the N+1 the bulk prime
 * exists to prevent.
 *
 * ## Measured, not assumed
 *
 * On scratch MySQL with 6,004 entities and 12,004 places, priming 200 names:
 *
 *                     before                              after
 *   entities   type=ALL,   rows=5,905,  15.86 ms    type=range, rows=200, 6.10 ms
 *   places     type=ALL,   rows=12,178, 29.50 ms    type=range, rows=200, 6.65 ms
 *
 * Rows examined stops scaling with the size of the estate and starts scaling with
 * the size of the chunk. That compounds: a 10,000-row file primes 50 times, so the
 * place lookup alone drops from roughly 609,000 row examinations to 10,000.
 *
 * Index-only. No column, constraint or data change, so it is safe to apply while
 * the estate is live and safe to roll back.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('entities', function (Blueprint $table): void {
            $table->index('name_normalized', 'entities_name_normalized_index');
        });

        Schema::table('distribution_places', function (Blueprint $table): void {
            $table->index('name_normalized', 'places_name_normalized_index');
        });
    }

    public function down(): void
    {
        // Named explicitly rather than derived, so the rollback drops exactly the
        // index this migration added and cannot collide with the composite uniques
        // that also mention `name_normalized`.
        Schema::table('entities', function (Blueprint $table): void {
            $table->dropIndex('entities_name_normalized_index');
        });

        Schema::table('distribution_places', function (Blueprint $table): void {
            $table->dropIndex('places_name_normalized_index');
        });
    }
};
