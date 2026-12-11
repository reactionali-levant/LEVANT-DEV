<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The account financial value is a plain number. The currency column goes.
 *
 * ## The decision
 *
 * `financial_value_amount` used to mean nothing without
 * `financial_value_currency` beside it — 65 could have been 65 USD or 65 TRY,
 * and the provider-billing price rule read both. The owner has withdrawn that:
 * the account financial value is just a number now, and no currency on it
 * carries business meaning anywhere.
 *
 * Keeping the column with a default, or forcing USD into it, would be worse
 * than dropping it. A column nothing reads but everything still writes is a
 * fact nobody maintains, and the next person to find a currency there would
 * reasonably believe it meant something.
 *
 * ## Deployment order matters, and it is NOT the ordinary one
 *
 * New code, rebuild caches, RESTART the long-running processes, verify they
 * came up, and only then migrate. `docs/project/OPERATIONS.md` § 2 carries the
 * commands ("A release that drops a column"); this note exists so an operator
 * reading the migration on its own does not reconstruct the shorter, wrong
 * version.
 *
 * Old code still WRITING this column before the drop is harmless — the column
 * is there and nullable, and nothing reads it any more. The danger is a worker
 * that is still alive AFTER it: the first job naming the removed field fails,
 * at runtime rather than at deploy time, on a queue nobody is watching.
 * `queue:restart` only asks a worker to stop after its current job, so the
 * supervisor restart plus the status check is what actually makes the
 * replacement true before the column disappears.
 *
 * There is no expand/contract dance beyond that: no reader has to be migrated
 * off anything, because the readers were removed in the same release.
 *
 * ## down() restores the column, not the data
 *
 * The values are gone once this runs. `down()` puts an empty column back so the
 * schema matches the previous migration's shape, which is what a rollback
 * needs; it cannot invent currencies nobody recorded. Stated rather than
 * implied, because a rollback that silently produced an all-NULL currency
 * column would look like data loss rather than the expected outcome.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('starlink_accounts', 'financial_value_currency')) {
            return;
        }

        Schema::table('starlink_accounts', function (Blueprint $table): void {
            $table->dropColumn('financial_value_currency');
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('starlink_accounts', 'financial_value_currency')) {
            return;
        }

        Schema::table('starlink_accounts', function (Blueprint $table): void {
            $table->char('financial_value_currency', 3)->nullable()->after('financial_value_amount');
        });
    }
};
