<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Structured master data for the unified account hierarchy:
 * Classification -> Entity -> Distribution Place.
 *
 * `name_normalized` carries the NFC-normalised, whitespace-collapsed form used
 * for duplicate detection and CSV matching. `name` keeps the operator's exact
 * input so display fidelity is never lost to normalisation.
 *
 * Uniqueness is scoped to the parent: two entities may legitimately own a
 * distribution place with the same name.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('classifications', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 160);
            $table->string('name_normalized', 160)->unique();
            $table->string('short_name', 60)->nullable();
            $table->string('code', 32)->nullable()->unique();
            $table->boolean('is_active')->default(true)->index();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('entities', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('classification_id')->constrained('classifications')->restrictOnDelete();
            $table->string('name', 160);
            $table->string('name_normalized', 160);
            $table->string('short_name', 60)->nullable();
            $table->string('code', 32)->nullable()->unique();
            $table->boolean('is_active')->default(true)->index();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['classification_id', 'name_normalized'], 'entities_parent_name_unique');
        });

        Schema::create('distribution_places', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('entity_id')->constrained('entities')->restrictOnDelete();
            $table->string('name', 160);
            $table->string('name_normalized', 160);
            $table->string('short_name', 60)->nullable();
            $table->string('code', 32)->nullable()->unique();
            $table->boolean('is_active')->default(true)->index();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['entity_id', 'name_normalized'], 'places_parent_name_unique');
        });

        // Aliases let a future import resolve known spelling variants without a
        // human re-mapping the same value every time. Never auto-populated.
        Schema::create('master_data_aliases', function (Blueprint $table): void {
            $table->id();
            $table->string('level', 24);
            $table->string('alias_normalized', 190);
            $table->unsignedBigInteger('target_id');
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['level', 'alias_normalized'], 'master_data_alias_unique');
            $table->index(['level', 'target_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('master_data_aliases');
        Schema::dropIfExists('distribution_places');
        Schema::dropIfExists('entities');
        Schema::dropIfExists('classifications');
    }
};
