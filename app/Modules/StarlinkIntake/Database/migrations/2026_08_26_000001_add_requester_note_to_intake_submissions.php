<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The requester's own note, in its own column.
 *
 * `intake_submissions.note` is the OPERATOR's completion note and it is sent to
 * the customer — `SubmissionStatusService::change()` writes it and
 * `OperatorBotService::notifyCustomerNote()` delivers it. The request wizard
 * captures a different thing: what the requester wrote when they filed the
 * request, before anyone had looked at it.
 *
 * Both were being written to `note`, so an operator completing a request
 * overwrote the requester's words with their own and nothing anywhere said so.
 * Two concepts, two columns.
 *
 * Additive and nullable, deliberately. Every existing row in `note` is an
 * operator completion note, and it stays exactly that: no backfill, no
 * relabelling of history, and a request filed before this column existed simply
 * has no requester note — which is true.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('intake_submissions', function (Blueprint $table): void {
            $table->text('requester_note')->nullable()->after('note');
        });
    }

    public function down(): void
    {
        /*
         * Drops the requesters' words. That is a real loss rather than a
         * presentational one, so this is a rollback for a failed deploy on the
         * day, not a routine reversal — by the time requests have been filed
         * through the wizard, the column holds data nothing else has a copy of.
         */
        Schema::table('intake_submissions', function (Blueprint $table): void {
            $table->dropColumn('requester_note');
        });
    }
};
