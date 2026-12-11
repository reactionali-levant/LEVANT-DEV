<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * An attempt held for internal handling.
 *
 * «الايميل مستخدم» on an attempt whose serial is registered on that very
 * account (owner decision, 2026-09-29): the device is that account's, so no
 * other account may take the serial and «خذ التالي» is not safe. Nothing
 * moves automatically — the serial is not rebound, the account is not
 * blocked, the request is not failed and the requester hears nothing. The
 * attempt stays ACTIVE (its account and serial still held by it) and is
 * marked, so every internal surface can say why it is not progressing.
 *
 * A marker beside the status rather than a new status: the attempt is still
 * `pending` in every sense the workflow already knows — Billing may still
 * activate it once the email is sorted out, or fail it — and a new status
 * would have to be taught to every active-slot rule, trigger and CHECK.
 * `hold_code` is a closed vocabulary; the marker stays as history when the
 * attempt is finally decided.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('intake_activation_jobs', function (Blueprint $table): void {
            $table->string('hold_code', 40)->nullable()->after('failure_reason_code');
            $table->timestamp('held_at')->nullable()->after('hold_code');
            $table->unsignedBigInteger('held_by_user_id')->nullable()->after('held_at');
        });

        /*
         * MySQL only, like the CHECK. On SQLite a foreign key cannot be added
         * to an existing table without Laravel rebuilding it, and the rebuild
         * silently drops the active-slot guard triggers the 2026_07_15
         * migration installed — `ActivationWorkflowInvariantTest` caught it.
         */
        if (DB::getDriverName() === 'mysql') {
            Schema::table('intake_activation_jobs', function (Blueprint $table): void {
                $table->foreign('held_by_user_id', 'intake_activation_job_held_by_fk')
                    ->references('id')->on('users')->nullOnDelete();
            });
            DB::statement("ALTER TABLE intake_activation_jobs ADD CONSTRAINT intake_activation_jobs_hold_code_chk CHECK (hold_code IS NULL OR hold_code IN ('email_used_known_serial'))");
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE intake_activation_jobs DROP CHECK intake_activation_jobs_hold_code_chk');
            Schema::table('intake_activation_jobs', function (Blueprint $table): void {
                $table->dropForeign('intake_activation_job_held_by_fk');
            });
        }

        Schema::table('intake_activation_jobs', function (Blueprint $table): void {
            $table->dropColumn(['hold_code', 'held_at', 'held_by_user_id']);
        });
    }
};
