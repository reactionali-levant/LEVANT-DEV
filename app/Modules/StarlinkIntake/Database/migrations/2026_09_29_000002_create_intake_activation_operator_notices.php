<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Informational Telegram notices to a Classification's Operators about one
 * activation attempt, each one a durable delivery obligation.
 *
 * Two events produce them, both from «الايميل مستخدم»
 * (`ActivationRolloverService`):
 *
 *  - `rollover_replaced` / `rollover_waiting` — the attempt's account was
 *    blocked and the same request continued on the next attempt (bound to a
 *    new account, or waiting for one);
 *  - `known_serial_hold` — the serial is registered on that very account, so
 *    nothing moved automatically and the request waits for internal handling.
 *
 * The rows are written INSIDE the business transaction, one per Operator
 * the notice is owed to, so a crash after commit still leaves the obligation
 * behind; the send happens after commit and never un-commits anything.
 *
 * ## Delivery
 *
 * `pending` → `sending` (a claim under the row lock, `attempt_count` +1,
 * `last_attempt_at`) → `sent` | `failed` | `uncertain`. `sent` is terminal.
 * `failed` is retried by `intake:activation-recover` (type `operator-notices`)
 * within the platform's bounded retry limit and backoff. `uncertain` — Telegram
 * may have delivered it — is never re-sent automatically, the same rule every
 * other activation delivery follows; a `sending` lease that outlives its
 * timeout becomes `uncertain` for the same reason. `superseded` means the
 * Operator was no longer owed it when a send came round (deactivated, or no
 * longer serving the Classification) and nothing was sent.
 *
 * `UNIQUE (activation_job_id, operator_id, kind)` is the idempotency rule: a
 * replayed callback plans the same rows, and only the first insert lands.
 * Retrying a notice only ever re-sends this Telegram message — it never
 * touches the account, the attempt or the request.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('intake_activation_operator_notices', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('activation_job_id');
            $table->foreign('activation_job_id', 'intake_operator_notice_job_fk')
                ->references('id')->on('intake_activation_jobs')->cascadeOnDelete();
            $table->unsignedBigInteger('operator_id');
            $table->foreign('operator_id', 'intake_operator_notice_operator_fk')
                ->references('id')->on('intake_operators')->cascadeOnDelete();
            $table->string('kind', 32);
            $table->string('status', 16)->default('pending');
            $table->unsignedInteger('attempt_count')->default(0);
            $table->timestamp('last_attempt_at')->nullable();
            $table->unsignedBigInteger('telegram_message_id')->nullable();
            $table->string('error_code', 64)->nullable();
            $table->timestamps();

            $table->unique(['activation_job_id', 'operator_id', 'kind'], 'intake_operator_notice_unique');
            $table->index(['status', 'last_attempt_at'], 'intake_operator_notice_retry_index');
        });

        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE intake_activation_operator_notices ADD CONSTRAINT intake_operator_notice_kind_chk CHECK (kind IN ('rollover_replaced','rollover_waiting','known_serial_hold'))");
            DB::statement("ALTER TABLE intake_activation_operator_notices ADD CONSTRAINT intake_operator_notice_status_chk CHECK (status IN ('pending','sending','sent','failed','uncertain','superseded'))");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('intake_activation_operator_notices');
    }
};
