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
        Schema::table('intake_activation_jobs', function (Blueprint $table): void {
            $table->foreignId('commercial_plan_id')->nullable()->after('package')
                ->constrained('commercial_plans')->restrictOnDelete();
            $table->foreignId('commercial_plan_price_id')->nullable()->after('commercial_plan_id')
                ->constrained('commercial_plan_prices')->restrictOnDelete();
            $table->string('commercial_plan_name_snapshot', 120)->nullable()->after('commercial_plan_price_id');
        });

        Schema::table('starlink_accounts', function (Blueprint $table): void {
            $table->foreignId('commercial_plan_id')->nullable()->after('financial_value_amount')
                ->constrained('commercial_plans')->restrictOnDelete();
            $table->foreignId('commercial_plan_price_id')->nullable()->after('commercial_plan_id')
                ->constrained('commercial_plan_prices')->restrictOnDelete();
        });

        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE intake_activation_jobs DROP CHECK intake_activation_jobs_package_chk');
            DB::statement("ALTER TABLE intake_activation_jobs ADD CONSTRAINT intake_activation_jobs_package_chk CHECK (package IN ('100gb', 'unlimited', 'commercial'))");
        }

        $this->restoreSqliteActivationGuards();
    }

    public function down(): void
    {
        // Refused before any DDL: MySQL's is not transactional, and a CHECK
        // narrowed under a commercial job would fail half-way, leaving the
        // table with none — and the columns carry the price evidence.
        if (DB::table('intake_activation_jobs')->where('package', 'commercial')->orWhereNotNull('commercial_plan_id')->exists()
            || DB::table('starlink_accounts')->whereNotNull('commercial_plan_id')->orWhereNotNull('commercial_plan_price_id')->exists()) {
            throw new RuntimeException('Commercial activations or account prices exist; retain this additive schema during rollback.');
        }
        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE intake_activation_jobs DROP CHECK intake_activation_jobs_package_chk');
            DB::statement("ALTER TABLE intake_activation_jobs ADD CONSTRAINT intake_activation_jobs_package_chk CHECK (package IN ('100gb', 'unlimited'))");
        }

        Schema::table('starlink_accounts', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('commercial_plan_price_id');
            $table->dropConstrainedForeignId('commercial_plan_id');
        });

        Schema::table('intake_activation_jobs', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('commercial_plan_price_id');
            $table->dropConstrainedForeignId('commercial_plan_id');
            $table->dropColumn('commercial_plan_name_snapshot');
        });

        $this->restoreSqliteActivationGuards();
    }

    /** SQLite rebuilds a table for constrained-column changes and drops manual triggers. */
    private function restoreSqliteActivationGuards(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            return;
        }

        foreach (['insert', 'update'] as $operation) {
            DB::statement("DROP TRIGGER IF EXISTS intake_activation_jobs_{$operation}_guard");
            DB::statement("CREATE TRIGGER intake_activation_jobs_{$operation}_guard BEFORE ".strtoupper($operation)." ON intake_activation_jobs BEGIN SELECT CASE WHEN (NEW.status IN ('waiting_for_account','pending','awaiting_failure_reason','dispatch_failed') AND (NEW.active_slot IS NULL OR NEW.active_slot <> 1)) OR (NEW.status IN ('activated','failed','cancelled') AND NEW.active_slot IS NOT NULL) OR NEW.status NOT IN ('waiting_for_account','pending','awaiting_failure_reason','dispatch_failed','activated','failed','cancelled') THEN RAISE(ABORT, 'invalid activation active_slot') END; END");
        }
    }
};
