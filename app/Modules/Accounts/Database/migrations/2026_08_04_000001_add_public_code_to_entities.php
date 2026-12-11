<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Entities get the public code Distribution Places already have.
 *
 * The Telegram request flow may now have to ask which Entity a request is for,
 * and it may not use the Entity's name to do it — a name is the company's
 * operational structure and this channel is a third party's. So the Entity
 * needs the same kind of identifier the Place has: opaque, short enough to type
 * on a phone, and stable once issued.
 *
 * Deliberately mirrors `2026_08_02_000001_add_public_code_to_distribution_places`
 * rather than inventing a second convention. Same column name, same width, same
 * nullability while the backfill runs, same unique index.
 *
 * Note the existing `entities.code` column is NOT this. That one is an optional
 * human-entered short name from the import — it can be null, it can be edited,
 * and nothing guarantees it is unguessable. Reusing it would have meant an
 * identifier a person chose being used where an opaque one is required.
 *
 * Nullable on purpose. Adding a NOT NULL column with a unique index to a
 * populated table is a table rewrite that cannot supply distinct values, so
 * this is the expand half: the column arrives empty, the backfill fills it
 * through the canonical service, and the verifier fails while any selectable
 * Entity is still missing one.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('entities', function (Blueprint $table): void {
            $table->char('public_code', 6)->nullable()->after('code');
            $table->unique('public_code', 'entities_public_code_unique');
        });
    }

    public function down(): void
    {
        Schema::table('entities', function (Blueprint $table): void {
            $table->dropUnique('entities_public_code_unique');
            $table->dropColumn('public_code');
        });
    }
};
