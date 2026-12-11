<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Gives the allocation queue the same protection under its new owner.
 *
 * `UNIQUE (intake_party_id, device_type, allocation_order)` is what stops two
 * accounts holding the same position in the hand-out queue. Once the queue is
 * keyed on the classification, that guarantee has to exist there too — otherwise
 * the constraint quietly stops applying the moment the old column is dropped.
 *
 * Runs after the data migration, so `classification_id` is already populated.
 * The old constraint is deliberately kept: two overlapping guarantees during the
 * compatibility window cost nothing, and dropping one before the new code has
 * been verified in production would remove the safety net early.
 *
 * MySQL treats NULLs as distinct in a unique index, so rows that legitimately
 * have no allocation_order (or no classification yet) do not collide.
 */
return new class extends Migration
{
    private const INDEX = 'starlink_accounts_classification_order_unique';

    public function up(): void
    {
        if (! Schema::hasTable('starlink_accounts')
            || ! Schema::hasColumn('starlink_accounts', 'classification_id')) {
            return;
        }
        if ($this->indexExists(self::INDEX)) {
            return;
        }

        // Refuse to create the index over data that would violate it — a failed
        // CREATE INDEX mid-deployment is far harder to reason about than an
        // explicit abort naming the rows at fault.
        $collisions = DB::table('starlink_accounts')
            ->whereNotNull('classification_id')
            ->whereNotNull('allocation_order')
            ->select('classification_id', 'device_type', 'allocation_order')
            ->groupBy('classification_id', 'device_type', 'allocation_order')
            ->havingRaw('COUNT(*) > 1')
            ->get();

        if ($collisions->isNotEmpty()) {
            throw new RuntimeException(sprintf(
                'cannot add %s: %d duplicate (classification_id, device_type, allocation_order) slot(s) exist. '
                .'Run classifications:verify-intake-consolidation for the detail.',
                self::INDEX,
                $collisions->count(),
            ));
        }

        Schema::table('starlink_accounts', function (Blueprint $table): void {
            $table->unique(['classification_id', 'device_type', 'allocation_order'], self::INDEX);
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('starlink_accounts') && $this->indexExists(self::INDEX)) {
            Schema::table('starlink_accounts', function (Blueprint $table): void {
                $table->dropUnique(self::INDEX);
            });
        }
    }

    private function indexExists(string $name): bool
    {
        foreach (Schema::getIndexes('starlink_accounts') as $index) {
            if (($index['name'] ?? null) === $name) {
                return true;
            }
        }

        return false;
    }
};
