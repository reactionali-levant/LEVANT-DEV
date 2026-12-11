<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A manual «تم تغيير الباقة» also owes Data Entry a follow-up (2026-10-24).
 *
 * Keep its request pair, identity, revision and completing actor as they were
 * when the request finished. It is not a verified provider execution, so it
 * never receives a fabricated execution row or key. Existing tasks stay
 * unchanged; this migration performs no recovery or Telegram delivery.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('activation_data_entry_tasks', function (Blueprint $table): void {
            $table->json('plan_change_completion')->nullable()->after('plan_change_execution_id');
        });
    }

    public function down(): void
    {
        Schema::table('activation_data_entry_tasks', function (Blueprint $table): void {
            $table->dropColumn('plan_change_completion');
        });
    }
};
