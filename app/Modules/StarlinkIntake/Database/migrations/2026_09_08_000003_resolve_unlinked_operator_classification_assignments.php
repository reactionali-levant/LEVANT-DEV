<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The last legacy step for operator assignments.
 *
 * `intake_operator_party` predates its own `classification_id`. The column
 * arrived nullable in `2026_07_29_000001`, was populated from the party during
 * the consolidation, and the (operator, classification) unique index went on
 * afterwards. A row whose party had no classification at that moment still
 * carries a NULL today, and a party that gained one later never came back for
 * it.
 *
 * Such a row is INERT — every operator query in the platform joins through
 * `classifications`, so it grants nothing. What it does is show up on an admin
 * screen as an assignment that exists, which produces the least actionable
 * incident report there is: "the operator is assigned but requests never reach
 * them".
 *
 * This is a repair, not a new model. Multi-classification for operators is what
 * the pivot has always been, and the carry of the older
 * `intake_parties.operator_id` fallback already ran in `2026_07_29_000006` and
 * is deliberately not repeated.
 *
 * Three rules, and the third is the one that makes it safe to run on live data:
 *
 *  - resolve ONLY what the row's own party proves. No inference from names,
 *    from a sibling assignment, or from "the operator's other branch".
 *  - never touch a row that already names a classification. An administrator
 *    may have changed it since, and this migration has no opinion about that.
 *  - a legacy row that would DUPLICATE an assignment the operator already holds
 *    is removed rather than resolved. Resolving it would hit the unique index
 *    and abort the migration halfway through a deploy — and the duplicate says
 *    nothing the surviving row does not already say.
 *
 * Anything else is left exactly as it is. Deleting an assignment row to tidy a
 * migration is not something this platform does.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('intake_operator_party')
            || ! Schema::hasColumn('intake_operator_party', 'classification_id')
            || ! Schema::hasColumn('intake_operator_party', 'intake_party_id')
            || ! Schema::hasTable('intake_parties')) {
            return;
        }

        $unresolved = DB::table('intake_operator_party')
            ->whereNull('classification_id')
            ->whereNotNull('intake_party_id')
            ->get(['id', 'intake_operator_id', 'intake_party_id']);

        foreach ($unresolved as $row) {
            $classificationId = DB::table('intake_parties')
                ->where('id', $row->intake_party_id)
                ->value('classification_id');

            if ($classificationId === null) {
                continue;
            }

            $alreadyHeld = DB::table('intake_operator_party')
                ->where('intake_operator_id', $row->intake_operator_id)
                ->where('classification_id', $classificationId)
                ->exists();

            if ($alreadyHeld) {
                DB::table('intake_operator_party')->where('id', $row->id)->delete();

                continue;
            }

            DB::table('intake_operator_party')
                ->where('id', $row->id)
                ->update([
                    'classification_id' => $classificationId,
                    'updated_at' => now(),
                ]);
        }
    }

    public function down(): void
    {
        /*
         * Deliberately not reversed.
         *
         * A resolved row is indistinguishable from one an administrator created
         * afterwards, so nulling it back would revoke a live assignment to undo
         * a migration — and the operator would keep appearing as assigned while
         * requests stopped reaching them, which is the exact defect this fixes.
         */
    }
};
