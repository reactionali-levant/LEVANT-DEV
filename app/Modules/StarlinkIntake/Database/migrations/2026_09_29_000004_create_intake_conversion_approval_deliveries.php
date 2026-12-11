<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The Classification Supervisor's approval card for one Operator conversion,
 * as a durable delivery obligation.
 *
 * Every conversion waits for a Supervisor (2026-09-29), so a card that never
 * arrived used to leave the request pending with nobody told: the card was one
 * `sendMessage` after commit and nothing remembered it. Now one row per
 * eligible Supervisor per conversion is written INSIDE the conversion
 * transaction, sent after commit, and retried by `intake:conversion-approvals-recover`.
 *
 * `revision` is the conversion's own `command_revision`. A card is only ever
 * sent while the request is still waiting on THIS conversion at THIS revision
 * — checked at every claim — so once the conversion is decided, or a newer
 * revision exists, an unsent card becomes `superseded` and is never sent. The
 * card's buttons carry the revision too, and the approval transaction's own
 * revision check stays the authority for anything already on a phone.
 *
 * `pending` → `sending` (claimed under the row lock, `attempt_count` +1) →
 * `sent` | `failed` | `uncertain`; `failed` retried within the bounded limit
 * and backoff; `uncertain` never re-sent automatically (Telegram may have
 * delivered it); `superseded` never sent. `UNIQUE (conversion_id,
 * supervisor_id)`: one card per Supervisor per conversion. The web Request
 * Center shows every pending conversion to its Supervisors regardless.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('intake_conversion_approval_deliveries', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('conversion_id');
            $table->foreign('conversion_id', 'intake_conv_delivery_conversion_fk')
                ->references('id')->on('intake_submission_conversions')->cascadeOnDelete();
            $table->unsignedBigInteger('supervisor_id');
            $table->foreign('supervisor_id', 'intake_conv_delivery_supervisor_fk')
                ->references('id')->on('intake_party_supervisors')->cascadeOnDelete();
            $table->unsignedInteger('revision');
            $table->string('status', 16)->default('pending');
            $table->unsignedInteger('attempt_count')->default(0);
            $table->timestamp('last_attempt_at')->nullable();
            $table->string('telegram_chat_id', 32)->nullable();
            $table->unsignedBigInteger('telegram_message_id')->nullable();
            $table->string('error_code', 64)->nullable();
            $table->timestamps();

            $table->unique(['conversion_id', 'supervisor_id'], 'intake_conv_delivery_unique');
            $table->index(['status', 'last_attempt_at'], 'intake_conv_delivery_retry_index');
        });

        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE intake_conversion_approval_deliveries ADD CONSTRAINT intake_conv_delivery_status_chk CHECK (status IN ('pending','sending','sent','failed','uncertain','superseded'))");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('intake_conversion_approval_deliveries');
    }
};
