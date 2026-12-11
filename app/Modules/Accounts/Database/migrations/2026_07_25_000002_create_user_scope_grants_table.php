<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Hierarchy visibility grants. Exactly one of the three foreign keys is set per
 * row — that gives real referential integrity (a polymorphic accessible_type /
 * accessible_id pair cannot) while keeping a single resolver code path.
 *
 * Inheritance is downward: a classification grant covers every entity and place
 * beneath it. Because starlink_accounts stores all three foreign keys, the
 * resolver never needs a recursive query.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_scope_grants', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('classification_id')->nullable()->constrained('classifications')->cascadeOnDelete();
            $table->foreignId('entity_id')->nullable()->constrained('entities')->cascadeOnDelete();
            $table->foreignId('distribution_place_id')->nullable()->constrained('distribution_places')->cascadeOnDelete();
            $table->foreignId('granted_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('granted_at');
            $table->timestamps();

            $table->unique(
                ['user_id', 'classification_id', 'entity_id', 'distribution_place_id'],
                'user_scope_grant_unique'
            );
            $table->index('user_id');
        });

        // SQLite cannot add a CHECK to an existing table without rebuilding it;
        // ScopeGrantService enforces the same invariant in PHP and tests cover
        // both drivers. Same split the allocation migration already uses.
        if (DB::getDriverName() === 'mysql') {
            DB::statement(
                'ALTER TABLE user_scope_grants ADD CONSTRAINT user_scope_grant_exactly_one_chk CHECK ('
                .'(classification_id IS NOT NULL) + (entity_id IS NOT NULL) + (distribution_place_id IS NOT NULL) = 1)'
            );
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('user_scope_grants');
    }
};
