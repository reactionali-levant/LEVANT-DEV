<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * An activation attempt carries the request's frozen configuration quote the
 * way it carries a fixed plan's price version, so activation success hands
 * the account the price the requester saw. Named after the Accounts quote
 * migration on purpose: migrations run in file-name order across modules and
 * the referenced table must exist first.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('intake_activation_jobs', function (Blueprint $table): void {
            $table->foreignId('commercial_price_quote_id')->nullable()->after('commercial_plan_price_id')
                ->constrained('commercial_price_quotes', 'id', 'iaj_price_quote_fk')
                ->restrictOnDelete();
        });
        $this->restoreSqliteActivationGuards();
    }

    public function down(): void
    {
        // Any data-block plan is live catalogue state: older code would offer
        // its BASE price as the whole product, and a filed quote or an
        // attempt's quote link would be lost. Every migration of this change
        // refuses on the same condition, so the first one rolled back stops
        // the rollback before anything is dropped — never half-way.
        if (Schema::hasColumn('commercial_plans', 'configuration_kind')
            && DB::table('commercial_plans')->where('configuration_kind', 'data_blocks')->exists()) {
            throw new RuntimeException('Data-block plans exist; retain this additive schema during rollback.');
        }
        Schema::table('intake_activation_jobs', function (Blueprint $table): void {
            $table->dropForeign(DB::getDriverName() === 'sqlite' ? ['commercial_price_quote_id'] : 'iaj_price_quote_fk');
            $table->dropColumn('commercial_price_quote_id');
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
