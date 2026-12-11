<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An Operator may convert a pending request into the operation it actually
 * needs — a «عطل» that turns out to be a temporarily stopped device becomes
 * «إعادة تفعيل جهاز موقوف» — without the Sender filing a second request.
 *
 * ## `intake_submissions.command_revision`
 *
 * How many times the request's type has changed. The Operator's buttons carry
 * it (`st:done:{id}:{rev}`), and a press whose revision is not the current one
 * is refused: a card drawn as «إعادة تفعيل» must never complete the same row
 * after it became a «عطل». Zero for every existing request, so the older
 * three-part buttons already on people's phones keep working until a request
 * is actually converted.
 *
 * ## `intake_submission_conversions`
 *
 * The history, one immutable row per conversion: from, to, what the request
 * carried before (the original problem or reason), its approval state before,
 * who converted it, why, and when. `intake_submissions.command` holds the
 * CURRENT type so the lifecycle machinery applies the right effect; these rows
 * are how "this was a fault, converted to a reactivation by X because …" stays
 * answerable later. Never updated; deleted only with the request itself.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('intake_submissions', function (Blueprint $table): void {
            $table->unsignedInteger('command_revision')->default(0)->after('command');
        });

        Schema::create('intake_submission_conversions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('submission_id')->constrained('intake_submissions')->cascadeOnDelete();
            $table->unsignedInteger('revision');
            $table->string('from_command', 64);
            $table->string('to_command', 64);
            $table->json('from_payload')->nullable();
            $table->string('previous_approval_status', 16);
            $table->string('new_approval_status', 16);
            $table->text('reason');
            $table->foreignId('converted_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('converted_by_operator_id')->nullable()->constrained('intake_operators')->nullOnDelete();
            $table->timestamp('created_at');

            $table->unique(['submission_id', 'revision'], 'intake_submission_conversion_revision_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('intake_submission_conversions');

        Schema::table('intake_submissions', function (Blueprint $table): void {
            $table->dropColumn('command_revision');
        });
    }
};
