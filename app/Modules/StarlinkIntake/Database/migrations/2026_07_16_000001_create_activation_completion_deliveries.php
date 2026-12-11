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
        Schema::create('intake_activation_completion_deliveries', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('activation_job_id');
            $table->foreign('activation_job_id', 'intake_activation_completion_job_fk')
                ->references('id')->on('intake_activation_jobs')->cascadeOnDelete();
            $table->string('event', 24);
            $table->string('status', 16)->default('pending');
            $table->unsignedInteger('attempt_count')->default(0);
            $table->timestamp('last_attempt_at')->nullable();
            $table->unsignedBigInteger('telegram_message_id')->nullable();
            $table->string('error_code', 64)->nullable();
            $table->timestamps();
            $table->unique(['activation_job_id', 'event'], 'intake_activation_completion_event_unique');
        });

        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE intake_activation_completion_deliveries ADD CONSTRAINT intake_activation_completion_event_chk CHECK (event IN ('sender_success','sender_failure','button_cleanup'))");
            DB::statement("ALTER TABLE intake_activation_completion_deliveries ADD CONSTRAINT intake_activation_completion_status_chk CHECK (status IN ('pending','sending','sent','failed','uncertain'))");
            DB::statement('ALTER TABLE intake_operational_alert_deliveries DROP CHECK intake_operational_alert_type_chk');
            DB::statement("ALTER TABLE intake_operational_alert_deliveries ADD CONSTRAINT intake_operational_alert_type_chk CHECK (alert_type IN ('waiting_for_account','missing_destinations','incomplete_data','activation_delivery_failed','billing_delivery_failed','telegram_uncertain','button_cleanup_failed','failure_dm_failed','invalid_relationship','permission_denied'))");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('intake_activation_completion_deliveries');
        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE intake_operational_alert_deliveries DROP CHECK intake_operational_alert_type_chk');
            DB::statement("ALTER TABLE intake_operational_alert_deliveries ADD CONSTRAINT intake_operational_alert_type_chk CHECK (alert_type IN ('waiting_for_account','missing_destinations','incomplete_data'))");
        }
    }
};
