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
        Schema::table('intake_activation_deliveries', function (Blueprint $table): void {
            $table->index(['status', 'last_attempt_at', 'id'], 'intake_activation_delivery_recovery_idx');
        });
        Schema::table('intake_activation_completion_deliveries', function (Blueprint $table): void {
            $table->index(['status', 'last_attempt_at', 'id'], 'intake_activation_completion_recovery_idx');
        });
        Schema::table('intake_activation_failure_prompts', function (Blueprint $table): void {
            $table->index(['active_slot', 'expires_at', 'id'], 'intake_activation_prompt_recovery_idx');
        });

        Schema::create('intake_activation_reconciliations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('activation_delivery_id')->nullable()->constrained('intake_activation_deliveries')->cascadeOnDelete();
            $table->foreignId('completion_delivery_id')->nullable()->constrained('intake_activation_completion_deliveries')->cascadeOnDelete();
            $table->foreignId('actor_user_id')->constrained('users')->restrictOnDelete();
            $table->string('previous_status', 16);
            $table->string('decision', 24);
            $table->unsignedBigInteger('telegram_message_id')->nullable();
            $table->string('evidence_note', 500);
            $table->timestamp('reconciled_at');
            $table->timestamps();

            $table->index(['activation_delivery_id', 'reconciled_at'], 'intake_activation_reconcile_delivery_idx');
            $table->index(['completion_delivery_id', 'reconciled_at'], 'intake_completion_reconcile_delivery_idx');
        });

        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE intake_activation_reconciliations ADD CONSTRAINT intake_activation_reconcile_target_chk CHECK ((activation_delivery_id IS NOT NULL AND completion_delivery_id IS NULL) OR (activation_delivery_id IS NULL AND completion_delivery_id IS NOT NULL))');
            DB::statement("ALTER TABLE intake_activation_reconciliations ADD CONSTRAINT intake_activation_reconcile_decision_chk CHECK (decision IN ('confirmed_delivered','confirmed_not_delivered'))");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('intake_activation_reconciliations');
        Schema::table('intake_activation_failure_prompts', fn (Blueprint $table) => $table->dropIndex('intake_activation_prompt_recovery_idx'));
        Schema::table('intake_activation_completion_deliveries', fn (Blueprint $table) => $table->dropIndex('intake_activation_completion_recovery_idx'));
        Schema::table('intake_activation_deliveries', fn (Blueprint $table) => $table->dropIndex('intake_activation_delivery_recovery_idx'));
    }
};
