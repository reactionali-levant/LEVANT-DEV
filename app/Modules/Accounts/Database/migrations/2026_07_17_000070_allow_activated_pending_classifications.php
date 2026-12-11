<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return;
        }
        if ($this->constraintExists('starlink_accounts_pending_classification_disabled_chk')) {
            DB::statement('ALTER TABLE starlink_accounts DROP CHECK starlink_accounts_pending_classification_disabled_chk');
        }
        if (! $this->constraintExists('starlink_accounts_pending_classification_allocation_chk')) {
            DB::statement("ALTER TABLE starlink_accounts ADD CONSTRAINT starlink_accounts_pending_classification_allocation_chk CHECK (pending_classification_hash IS NULL OR allocation_status IN ('activated','disabled'))");
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return;
        }
        DB::table('starlink_accounts')->whereNotNull('pending_classification_hash')
            ->where('allocation_status', 'activated')->update(['allocation_status' => 'disabled']);
        if ($this->constraintExists('starlink_accounts_pending_classification_allocation_chk')) {
            DB::statement('ALTER TABLE starlink_accounts DROP CHECK starlink_accounts_pending_classification_allocation_chk');
        }
        if (! $this->constraintExists('starlink_accounts_pending_classification_disabled_chk')) {
            DB::statement("ALTER TABLE starlink_accounts ADD CONSTRAINT starlink_accounts_pending_classification_disabled_chk CHECK (pending_classification_hash IS NULL OR allocation_status = 'disabled')");
        }
    }

    private function constraintExists(string $name): bool
    {
        return DB::table('information_schema.table_constraints')
            ->where('constraint_schema', DB::getDatabaseName())
            ->where('table_name', 'starlink_accounts')
            ->where('constraint_name', $name)
            ->where('constraint_type', 'CHECK')
            ->exists();
    }
};
