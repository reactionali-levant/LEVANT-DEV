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
            // `type` is intentionally retained untouched: its legacy semantics
            // have not been audited. Allocation uses only `device_type`.
            $table->string('device_type', 16)->nullable()->after('type')->index();
            $table->foreignId('intake_party_id')->nullable()->after('device_type')->constrained('intake_parties')->restrictOnDelete();
            $table->string('allocation_status', 24)->default('disabled')->after('service_status')->index();
            $table->unsignedInteger('allocation_order')->nullable()->after('allocation_status');
            $table->string('entity', 120)->nullable()->after('account_name');
            $table->string('distribution_place', 160)->nullable()->after('entity');
            $table->string('package', 32)->nullable()->after('distribution_place');
            $table->timestamp('reserved_at')->nullable()->after('package');
            $table->timestamp('activated_at')->nullable()->after('reserved_at');
            $table->foreignId('activated_by_user_id')->nullable()->after('activated_at')->constrained('users')->nullOnDelete();

            $table->index(['intake_party_id', 'device_type', 'allocation_status', 'allocation_order'], 'starlink_accounts_allocation_lookup_idx');
        });

        // MySQL production can add CHECK constraints to an existing table.
        // SQLite cannot do so without rebuilding the table; model/domain
        // validation still applies there and is covered by tests.
        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE starlink_accounts ADD CONSTRAINT starlink_accounts_device_type_chk CHECK (device_type IS NULL OR device_type IN ('standard', 'mini'))");
            DB::statement("ALTER TABLE starlink_accounts ADD CONSTRAINT starlink_accounts_allocation_status_chk CHECK (allocation_status IN ('available', 'reserved', 'activated', 'disabled'))");
            DB::statement("ALTER TABLE starlink_accounts ADD CONSTRAINT starlink_accounts_package_chk CHECK (package IS NULL OR package IN ('100gb', 'unlimited'))");
            DB::statement("ALTER TABLE starlink_accounts ADD CONSTRAINT starlink_accounts_available_ready_chk CHECK (allocation_status <> 'available' OR (device_type IS NOT NULL AND intake_party_id IS NOT NULL AND allocation_order IS NOT NULL))");
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'mysql') {
            foreach ([
                'starlink_accounts_device_type_chk',
                'starlink_accounts_allocation_status_chk',
                'starlink_accounts_package_chk',
                'starlink_accounts_available_ready_chk',
            ] as $constraint) {
                DB::statement("ALTER TABLE starlink_accounts DROP CHECK {$constraint}");
            }
        }

        // Drop FK constraints first: MySQL may use the composite allocation
        // index to enforce intake_party_id, so that index cannot be removed
        // while the FK still exists.
        Schema::table('starlink_accounts', function (Blueprint $table): void {
            $table->dropForeign(['activated_by_user_id']);
            $table->dropForeign(['intake_party_id']);
        });

        Schema::table('starlink_accounts', function (Blueprint $table): void {
            $table->dropIndex('starlink_accounts_allocation_lookup_idx');
            $table->dropIndex(['device_type']);
            $table->dropIndex(['allocation_status']);
        });

        Schema::table('starlink_accounts', function (Blueprint $table): void {
            $table->dropColumn([
                'device_type', 'intake_party_id', 'allocation_status', 'allocation_order',
                'entity', 'distribution_place', 'package', 'reserved_at', 'activated_at',
                'activated_by_user_id',
            ]);
        });
    }
};
