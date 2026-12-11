<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('intake_operational_alert_deliveries', function (Blueprint $table): void {
            $table->id();
            $table->string('event_key', 96);
            $table->string('alert_type', 32);
            $table->foreignId('submission_id')->constrained('intake_submissions')->cascadeOnDelete();
            $table->foreignId('bot_admin_id')->constrained('intake_bot_admins')->cascadeOnDelete();
            $table->string('status', 16)->default('pending');
            $table->timestamp('attempted_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->string('error_code', 64)->nullable();
            $table->timestamps();

            $table->unique(['event_key', 'bot_admin_id'], 'intake_operational_alert_recipient_unique');
            $table->index(['submission_id', 'alert_type'], 'intake_operational_alert_submission_idx');
        });

        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE intake_operational_alert_deliveries ADD CONSTRAINT intake_operational_alert_type_chk CHECK (alert_type IN ('waiting_for_account', 'missing_destinations', 'incomplete_data'))");
            DB::statement("ALTER TABLE intake_operational_alert_deliveries ADD CONSTRAINT intake_operational_alert_status_chk CHECK (status IN ('pending', 'sent', 'failed'))");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('intake_operational_alert_deliveries');
    }
};
