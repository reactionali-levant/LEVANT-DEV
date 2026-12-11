<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What the supplier's «✅» did to the request it was asked about.
 *
 * A positive answer used to return the request to its Operator, who then had
 * to finish a request whose only open question the supplier had just closed —
 * and the requester was sent «تمت تسوية الدفع، وطلبك ما زال قيد المتابعة», a
 * payment fact about the supplier's side of the business. The owner ruled
 * (2026-10-04) that the positive answer IS the request's completion: it is
 * finished `done`, in the answer's own transaction, through the same
 * completion boundary an Operator's «إنهاء» uses.
 *
 * `completion_outcome` records which of the possible results that answer had,
 * because they lead different places and the notices owed after commit are
 * decided from it:
 *
 *   * `request_completed` — the request finished `done`; the requester is owed
 *     its ordinary completion message and nobody else is told anything.
 *   * `account_not_matched`, `draft_staged`, `not_actionable` — the completion
 *     refused (the same refusals an Operator's completion has) and wrote
 *     nothing; the request is back with its Operator, who is told why.
 *   * `request_not_open` — the request had already finished some other way;
 *     nothing is owed.
 *
 * NULL for every other handoff: a «❌», a withdrawal, one still waiting, and
 * every handoff answered before this release. Nothing is backfilled — those
 * answers really did return their request to the Operator.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('intake_supplier_handoffs', function (Blueprint $table): void {
            $table->string('completion_outcome', 32)->nullable()->after('outcome_note');
        });

        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE intake_supplier_handoffs ADD CONSTRAINT intake_handoff_completion_chk CHECK (completion_outcome IS NULL OR (status = 'resolved' AND completion_outcome IN ('request_completed','account_not_matched','draft_staged','not_actionable','request_not_open')))");
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE intake_supplier_handoffs DROP CHECK intake_handoff_completion_chk');
        }

        Schema::table('intake_supplier_handoffs', function (Blueprint $table): void {
            $table->dropColumn('completion_outcome');
        });
    }
};
