<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Preserves the intake party's single fallback operator.
 *
 * `intake_parties.operator_id` predates the `intake_operator_party` pivot and
 * was still read as a fallback: if a party had no pivot rows, routing used that
 * one operator. The pivot is the only assignment under the classification, so
 * without this step a party whose operator was recorded only in the old column
 * would silently end up with no operator at all — requests would route to the
 * global fallback group instead of the team that handles them.
 *
 * Idempotent: insertOrIgnore against the (operator, classification) unique
 * index, so re-running adds nothing and never disturbs an assignment an
 * administrator has since changed.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('intake_parties')
            || ! Schema::hasColumn('intake_parties', 'operator_id')
            || ! Schema::hasTable('intake_operator_party')
            || ! Schema::hasColumn('intake_operator_party', 'classification_id')) {
            return;
        }

        $rows = DB::table('intake_parties')
            ->whereNotNull('operator_id')
            ->whereNotNull('classification_id')
            ->get(['id', 'operator_id', 'classification_id']);

        foreach ($rows as $row) {
            // Only where the classification has no operator yet. A party's
            // legacy operator was a fallback, not an addition — it must not
            // appear alongside an explicit pivot assignment.
            $alreadyAssigned = DB::table('intake_operator_party')
                ->where('classification_id', $row->classification_id)
                ->exists();

            if ($alreadyAssigned) {
                continue;
            }

            DB::table('intake_operator_party')->insertOrIgnore([
                'intake_operator_id' => $row->operator_id,
                'classification_id' => $row->classification_id,
                'intake_party_id' => $row->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        // Deliberately not reversed. These rows are indistinguishable from an
        // assignment an administrator made afterwards, and deleting an operator
        // assignment to undo a migration would break live routing.
    }
};
