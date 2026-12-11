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
        Schema::create('intake_activation_jobs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('submission_id')->constrained('intake_submissions')->restrictOnDelete();
            $table->unsignedInteger('attempt_number');
            $table->foreignId('starlink_account_id')->nullable()->constrained('starlink_accounts')->restrictOnDelete();
            $table->foreignId('intake_party_id')->constrained('intake_parties')->restrictOnDelete();
            $table->string('classification_name_snapshot', 120);
            $table->string('device_type', 16);
            $table->string('package', 32);
            $table->string('identifier_type', 16);
            $table->string('identifier_value', 120);
            $table->string('customer_name', 120);
            $table->string('entity', 120);
            $table->string('distribution_place', 160);
            $table->string('status', 32)->index();
            $table->unsignedTinyInteger('active_slot')->nullable();
            $table->foreignId('processed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('processed_at')->nullable();
            $table->string('failure_reason', 500)->nullable();
            $table->timestamps();

            $table->unique(['submission_id', 'attempt_number'], 'intake_activation_job_attempt_unique');
            $table->unique(['submission_id', 'active_slot'], 'intake_activation_job_submission_active_unique');
            $table->unique(['starlink_account_id', 'active_slot'], 'intake_activation_job_account_active_unique');
            $table->index(['intake_party_id', 'device_type', 'status'], 'intake_activation_job_inventory_idx');
        });

        $this->addJobConstraints();

        Schema::create('intake_activation_deliveries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('activation_job_id')->constrained('intake_activation_jobs')->cascadeOnDelete();
            $table->string('destination', 16);
            $table->string('telegram_chat_id', 32);
            $table->unsignedBigInteger('telegram_topic_id')->nullable();
            $table->unsignedBigInteger('telegram_message_id')->nullable();
            $table->string('status', 16)->default('pending')->index();
            $table->unsignedInteger('attempt_count')->default(0);
            $table->timestamp('last_attempt_at')->nullable();
            $table->string('error_code', 64)->nullable();
            $table->timestamps();
            $table->unique(['activation_job_id', 'destination'], 'intake_activation_delivery_destination_unique');
        });

        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE intake_activation_deliveries ADD CONSTRAINT intake_activation_deliveries_destination_chk CHECK (destination IN ('activation', 'billing'))");
            DB::statement("ALTER TABLE intake_activation_deliveries ADD CONSTRAINT intake_activation_deliveries_status_chk CHECK (status IN ('pending', 'sending', 'sent', 'failed', 'uncertain'))");
        }

        Schema::create('intake_activation_actions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('activation_job_id')->constrained('intake_activation_jobs')->cascadeOnDelete();
            $table->char('token_hash', 64)->unique();
            $table->string('action', 16);
            $table->timestamp('expires_at')->index();
            $table->foreignId('claimed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('claimed_at')->nullable();
            $table->timestamp('consumed_at')->nullable();
            $table->timestamp('invalidated_at')->nullable();
            $table->timestamps();
            $table->unique(['activation_job_id', 'action'], 'intake_activation_job_action_unique');
        });

        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE intake_activation_actions ADD CONSTRAINT intake_activation_actions_type_chk CHECK (action IN ('activate', 'fail'))");
        }

        Schema::create('intake_activation_failure_prompts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('activation_job_id')->constrained('intake_activation_jobs')->cascadeOnDelete();
            $table->foreignId('billing_user_id')->constrained('users')->restrictOnDelete();
            $table->string('telegram_user_id', 32);
            $table->unsignedBigInteger('telegram_message_id')->nullable();
            $table->string('status', 16);
            $table->unsignedTinyInteger('active_slot')->nullable();
            $table->timestamp('expires_at')->index();
            $table->timestamps();
            $table->unique(['activation_job_id', 'active_slot'], 'intake_activation_failure_prompt_active_unique');
        });

        $this->addFailurePromptConstraints();
    }

    private function addJobConstraints(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE intake_activation_jobs ADD CONSTRAINT intake_activation_jobs_status_chk CHECK (status IN ('waiting_for_account', 'pending', 'awaiting_failure_reason', 'dispatch_failed', 'activated', 'failed', 'cancelled'))");
            DB::statement("ALTER TABLE intake_activation_jobs ADD CONSTRAINT intake_activation_jobs_active_slot_chk CHECK ((status IN ('waiting_for_account', 'pending', 'awaiting_failure_reason', 'dispatch_failed') AND active_slot IS NOT NULL AND active_slot = 1) OR (status IN ('activated', 'failed', 'cancelled') AND active_slot IS NULL))");
            DB::statement("ALTER TABLE intake_activation_jobs ADD CONSTRAINT intake_activation_jobs_device_type_chk CHECK (device_type IN ('standard', 'mini'))");
            DB::statement("ALTER TABLE intake_activation_jobs ADD CONSTRAINT intake_activation_jobs_package_chk CHECK (package IN ('100gb', 'unlimited'))");
            DB::statement("ALTER TABLE intake_activation_jobs ADD CONSTRAINT intake_activation_jobs_identifier_type_chk CHECK (identifier_type IN ('ut', 'serial'))");

            return;
        }

        if (DB::getDriverName() === 'sqlite') {
            foreach (['insert', 'update'] as $operation) {
                DB::statement("CREATE TRIGGER intake_activation_jobs_{$operation}_guard BEFORE ".strtoupper($operation)." ON intake_activation_jobs BEGIN SELECT CASE WHEN (NEW.status IN ('waiting_for_account','pending','awaiting_failure_reason','dispatch_failed') AND (NEW.active_slot IS NULL OR NEW.active_slot <> 1)) OR (NEW.status IN ('activated','failed','cancelled') AND NEW.active_slot IS NOT NULL) OR NEW.status NOT IN ('waiting_for_account','pending','awaiting_failure_reason','dispatch_failed','activated','failed','cancelled') THEN RAISE(ABORT, 'invalid activation active_slot') END; END");
            }
        }
    }

    private function addFailurePromptConstraints(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE intake_activation_failure_prompts ADD CONSTRAINT intake_activation_failure_prompts_status_chk CHECK (status IN ('sending', 'ready', 'consumed', 'closed', 'abandoned'))");
            DB::statement("ALTER TABLE intake_activation_failure_prompts ADD CONSTRAINT intake_activation_failure_prompts_active_slot_chk CHECK ((status IN ('sending', 'ready') AND active_slot IS NOT NULL AND active_slot = 1) OR (status IN ('consumed', 'closed', 'abandoned') AND active_slot IS NULL))");

            return;
        }

        if (DB::getDriverName() === 'sqlite') {
            foreach (['insert', 'update'] as $operation) {
                DB::statement("CREATE TRIGGER intake_activation_failure_prompts_{$operation}_guard BEFORE ".strtoupper($operation)." ON intake_activation_failure_prompts BEGIN SELECT CASE WHEN (NEW.status IN ('sending','ready') AND (NEW.active_slot IS NULL OR NEW.active_slot <> 1)) OR (NEW.status IN ('consumed','closed','abandoned') AND NEW.active_slot IS NOT NULL) OR NEW.status NOT IN ('sending','ready','consumed','closed','abandoned') THEN RAISE(ABORT, 'invalid failure prompt active_slot') END; END");
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('intake_activation_failure_prompts');
        Schema::dropIfExists('intake_activation_actions');
        Schema::dropIfExists('intake_activation_deliveries');
        Schema::dropIfExists('intake_activation_jobs');
    }
};
