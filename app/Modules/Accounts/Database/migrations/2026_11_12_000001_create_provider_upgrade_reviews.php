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
        Schema::create('provider_upgrade_review_states', function (Blueprint $table): void {
            $table->unsignedBigInteger('starlink_account_id')->primary();
            $table->foreign('starlink_account_id')->references('id')->on('starlink_accounts')->cascadeOnDelete();
            $table->unsignedBigInteger('generation')->default(0);
            $table->char('evidence_digest', 64);
        });
        Schema::create('provider_upgrade_reviews', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('starlink_account_id')->index();
            $table->foreign('starlink_account_id')->references('id')->on('starlink_accounts')->cascadeOnDelete();
            $table->unsignedBigInteger('reviewed_by_user_id');
            $table->string('service_line_id', 64);
            $table->char('evidence_digest', 64);
            $table->char('account_revision', 64);
            $table->timestamp('invalidated_at')->nullable();
            $table->unsignedBigInteger('commercial_plan_id');
            $table->unsignedBigInteger('commercial_plan_price_id');
            $table->unsignedBigInteger('operation_watermark')->default(0);
            $table->uuid('sync_operation_id')->unique();
            $table->timestamp('reviewed_at');
            $table->timestamp('expires_at');
        });
    }

    public function down(): void
    {
        if (DB::table('provider_upgrade_reviews')->exists()) {
            throw new RuntimeException('Reviewed upgrade evidence exists; refusing destructive rollback.');
        }
        Schema::dropIfExists('provider_upgrade_reviews');
        Schema::dropIfExists('provider_upgrade_review_states');
    }
};
