<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * «سجل عمليات Starlink» — one row per operation that changed, or tried to
 * change, something on Starlink, and per change a sync found that nobody
 * recorded.
 *
 * A table of its own rather than `audit_events`, because the page filters on
 * the ACCOUNT, the SERIAL, the operation, the source, the result and two
 * different people — and in `audit_events` every one of those would be a key
 * inside unindexed JSON metadata. A filter over that is a scan of the whole
 * platform trail, and a page that reads JSON keys is one schema drift away
 * from showing nothing.
 *
 * Append-only: the model refuses an update and a delete, and nothing writes
 * this table except `StarlinkOperationEventRecorder`. The account columns are
 * a SNAPSHOT taken when the event happened, so a renumbered or transferred
 * account still shows what it was then; `starlink_account_id` is the live link
 * and may be nulled when the account row goes.
 *
 * Never stored, by construction — there is no column for any of it: cookies,
 * Starlink or LEVANT tokens, Authorization headers, passwords, verification
 * codes, request bodies, provider responses. `details` is JSON, and the
 * recorder writes only an allow-listed handful of scalar keys into it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('starlink_operation_events', function (Blueprint $table): void {
            $table->id();

            // The reporter's id for this event: a replay is recognised by it,
            // and the unique index settles a race.
            $table->uuid('event_uuid')->unique();

            // sha256 of the reporter's normalized facts. A replay of the id is
            // honoured only when it describes the SAME event: same person and
            // this digest. Null for what the server records itself.
            $table->char('client_digest', 64)->nullable();

            // Ties an operation to the fresh sync that followed it, so that
            // sync does not record the change a second time as unexplained.
            $table->uuid('correlation_id')->nullable()->index('starlink_op_events_correlation_idx');

            $table->string('operation', 48);
            $table->string('source', 24);
            $table->string('result', 24);

            $table->foreignId('starlink_account_id')->nullable()->constrained('starlink_accounts')->nullOnDelete();

            // Snapshots, as they were when it happened.
            $table->string('account_number', 32)->nullable()->index('starlink_op_events_number_idx');
            $table->string('account_name', 255)->nullable();
            $table->string('serial_number', 64)->nullable()->index('starlink_op_events_serial_idx');
            $table->string('service_line_id', 64)->nullable();
            $table->string('acc_number', 64)->nullable();

            // Who did it, and who saw it. An operation through the Extension or
            // Starlink's own page is PERFORMED by the paired employee; a change
            // a sync found that nobody recorded has no performer and is
            // OBSERVED by the person whose sync found it.
            $table->foreignId('performed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('observed_by_user_id')->nullable()->constrained('users')->nullOnDelete();

            $table->string('previous_value', 120)->nullable();
            $table->string('new_value', 120)->nullable();
            $table->string('product_id', 128)->nullable();
            $table->string('error_code', 64)->nullable();
            $table->string('extension_version', 32)->nullable();

            // Allow-listed technical facts for the details drawer — never a
            // body, a header or a response.
            $table->json('details')->nullable();

            // WHEN IT HAPPENED — the one time the page shows, filters and
            // orders by, and the order supersession reads. For an operation
            // the Extension reported with a TRUSTED client time (see
            // ClientOperationTime) it is that time; otherwise it is when LEVANT
            // received the row. It is stored rather than computed so the
            // indexes below serve both the page and the supersession query.
            //
            // It used to be receipt time for everything, which the Extension's
            // outbox made wrong: an operation at 20:00 delivered at 22:00 read
            // as 22:00, and a delayed pause could land after a cancellation
            // another browser had already recorded, and outlive it.
            $table->timestamp('occurred_at');

            // Where occurred_at came from: `client` (the Extension's operation
            // time, trusted), `server` (an event LEVANT itself created, e.g. a
            // sync's observation), or `received` (a reported operation whose
            // time could not be trusted, so occurred_at is only an UPPER bound
            // on when it happened — its order against other events is not
            // proven, and nothing may be inferred from it).
            $table->string('occurred_at_source', 16);

            // What the Extension said, kept whether or not it was trusted —
            // the evidence for a diagnosis of a wrong clock. Null for an event
            // LEVANT created and for a client that sent none.
            //
            // TEXT, not a TIMESTAMP, on purpose: it is never ordered, filtered
            // or indexed, and a wrong clock is exactly when it matters. MySQL's
            // TIMESTAMP holds 1970–2038 only, so a browser claiming 1960 or 2999
            // — well-formed, and correctly untrusted — failed the INSERT and
            // lost the operation it described. It is the claim's canonical UTC
            // spelling (ClientOperationTime::CANONICAL_FORMAT), always 24
            // characters for any year a strict stamp can name.
            $table->string('client_occurred_at', 24)->nullable();

            // created_at is when LEVANT RECEIVED the row — the receipt time
            // the page shows beside a delayed operation. No second column.
            $table->timestamps();

            $table->index('occurred_at', 'starlink_op_events_occurred_idx');
            $table->index(['operation', 'occurred_at'], 'starlink_op_events_operation_idx');
            $table->index(['result', 'occurred_at'], 'starlink_op_events_result_idx');
            $table->index(['source', 'occurred_at'], 'starlink_op_events_source_idx');
            $table->index(['starlink_account_id', 'occurred_at'], 'starlink_op_events_account_idx');
            $table->index(['performed_by_user_id', 'occurred_at'], 'starlink_op_events_performer_idx');
            $table->index(['observed_by_user_id', 'occurred_at'], 'starlink_op_events_observer_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('starlink_operation_events');
    }
};
