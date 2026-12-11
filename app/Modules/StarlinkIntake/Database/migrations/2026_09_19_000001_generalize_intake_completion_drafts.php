<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The completion card becomes the ONE operator interaction, for every request
 * type and both outcomes.
 *
 * ## What changed upstream of this table
 *
 * Pressing an outcome — «تم الإيقاف», «تم الحل», «لم يتم» — used to update the
 * submission and notify the requester immediately, then offer a note. The owner
 * reversed that order: the note opportunity comes BEFORE the customer hears
 * anything, because a note attached after the fact arrives as a second message
 * about a decision the customer has already read and acted on.
 *
 * So the outcome is now STAGED rather than applied. It lives here until إنهاء,
 * which means this table stopped being "the optional fields for a completion
 * that already happened" and became "the completion that has not happened yet".
 *
 * ## Additive only, and every column nullable
 *
 * No column is dropped, renamed or re-typed, and nothing is backfilled. A draft
 * open when this deploys keeps its `financial_status`, its `account_note` and
 * its card message; it simply has no staged outcome, which is exactly what the
 * finaliser refuses to guess. See `target_status`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('intake_completion_drafts', function (Blueprint $table): void {
            /*
             * Which outcome the operator chose, staged.
             *
             * NULLABLE on purpose, and the null case is a real state rather
             * than a default waiting to be filled: it is what every draft
             * created before this deployment carries.
             *
             * `RequestCompletionService` refuses to finalise one. Inferring
             * `done` would be almost always right — the old card only opened on
             * a successful lifecycle press — and "almost always" is not a basis
             * for completing somebody's request, applying an account effect and
             * telling a customer it happened. The operator presses the outcome
             * again, the draft is reused by `submission_id`, and nothing they
             * typed is lost.
             *
             * A string rather than an enum column: `IntakeSubmission` already
             * stores its status as one, and a second vocabulary for the same
             * two values is how they drift.
             */
            $table->string('target_status', 16)->nullable()->after('operator_telegram_id');

            /*
             * The message the CUSTOMER will receive, held until إنهاء.
             *
             * Deliberately not `intake_submissions.note` while the card is
             * open. That column is the request's canonical customer-facing note
             * and is read by `/ملاحظة` and by the requester's own screens;
             * writing a half-finished card into it would publish an operator's
             * draft to the person they are still deciding what to tell.
             *
             * It is also deliberately not `account_note` beside it. That one is
             * internal and goes to `starlink_accounts.notes`; this one is sent.
             * The card labels them apart for the same reason.
             */
            $table->text('customer_note')->nullable()->after('account_note');

            /*
             * The Operator's ORIGINAL request message, so its buttons can be
             * retired once the outcome is durably staged.
             *
             * An operator scrolling their chat could not tell which requests
             * they had already handled: every card kept its action keyboard.
             * Both halves are needed — a message id means nothing without the
             * chat it lives in — and both are nullable because a completion can
             * legitimately start from a surface that has no Telegram message
             * behind it, such as the Requests page.
             */
            $table->string('origin_chat_id', 32)->nullable()->after('card_message_id');
            $table->unsignedBigInteger('origin_message_id')->nullable()->after('origin_chat_id');
        });
    }

    public function down(): void
    {
        Schema::table('intake_completion_drafts', function (Blueprint $table): void {
            $table->dropColumn(['target_status', 'customer_note', 'origin_chat_id', 'origin_message_id']);
        });
    }
};
