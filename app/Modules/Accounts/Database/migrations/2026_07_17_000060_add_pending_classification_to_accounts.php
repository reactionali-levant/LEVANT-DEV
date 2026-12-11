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
        Schema::table('starlink_accounts', function (Blueprint $table): void {
            $table->string('pending_classification_name')->nullable()->after('intake_party_id');
            $table->char('pending_classification_hash', 64)->nullable()->after('pending_classification_name');
            $table->index(
                ['pending_classification_hash', 'allocation_status', 'id'],
                'starlink_accounts_pending_classification_idx',
            );
        });
        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE starlink_accounts ADD CONSTRAINT starlink_accounts_pending_classification_pair_chk CHECK ((pending_classification_name IS NULL AND pending_classification_hash IS NULL) OR (pending_classification_name IS NOT NULL AND pending_classification_hash IS NOT NULL))');
            DB::statement("ALTER TABLE starlink_accounts ADD CONSTRAINT starlink_accounts_pending_classification_disabled_chk CHECK (pending_classification_hash IS NULL OR allocation_status = 'disabled')");
            DB::statement('ALTER TABLE starlink_accounts ADD CONSTRAINT starlink_accounts_pending_classification_party_chk CHECK (pending_classification_hash IS NULL OR intake_party_id IS NULL)');
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE starlink_accounts DROP CHECK starlink_accounts_pending_classification_party_chk');
            DB::statement('ALTER TABLE starlink_accounts DROP CHECK starlink_accounts_pending_classification_disabled_chk');
            DB::statement('ALTER TABLE starlink_accounts DROP CHECK starlink_accounts_pending_classification_pair_chk');
        }
        Schema::table('starlink_accounts', function (Blueprint $table): void {
            $table->dropIndex('starlink_accounts_pending_classification_idx');
            $table->dropColumn(['pending_classification_name', 'pending_classification_hash']);
        });
    }
};
