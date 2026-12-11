<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Expands starlink_accounts into the single unified account table.
 *
 * Additive only — nothing is dropped or renamed. The pre-existing free-text
 * `entity`, `distribution_place` and `package` columns stay exactly as they
 * are: they are RESERVATION SNAPSHOTS written by the activation workflow and
 * still read by it. The new *_id foreign keys carry the OPERATIONAL current
 * state, which is a different category with a different lifecycle. Collapsing
 * the two is what the contract migration will consider later, once every
 * caller has moved.
 *
 * `inventory_service_status` takes over the machine-critical two-value rule
 * (فعال / غير فعال) that drives allocation. The legacy `service_status` column
 * keeps its data and becomes the broad operational state inherited from the
 * Levant Link domain (suspended, blocked, electrical failure, ...). Today's
 * values are valid in both domains, so the backfill is loss-free.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('starlink_accounts', function (Blueprint $table): void {
            // --- Operational current state: structured hierarchy -------------
            $table->foreignId('classification_id')->nullable()->after('intake_party_id')
                ->constrained('classifications')->restrictOnDelete();
            $table->foreignId('entity_id')->nullable()->after('classification_id')
                ->constrained('entities')->restrictOnDelete();
            $table->foreignId('distribution_place_id')->nullable()->after('entity_id')
                ->constrained('distribution_places')->restrictOnDelete();

            // Unresolved imported hierarchy values awaiting a human mapping.
            $table->string('pending_entity_name', 160)->nullable()->after('pending_classification_hash');
            $table->char('pending_entity_hash', 64)->nullable()->after('pending_entity_name');
            $table->string('pending_distribution_place_name', 160)->nullable()->after('pending_entity_hash');
            $table->char('pending_distribution_place_hash', 64)->nullable()->after('pending_distribution_place_name');

            // --- Operational availability (distinct from allocation_status) --
            $table->string('availability_status', 24)->default('available')->after('allocation_status');

            // --- Status separation ------------------------------------------
            $table->string('inventory_service_status')->nullable()->after('service_status');

            // --- Financial / administrative ---------------------------------
            $table->string('financial_status', 120)->nullable()->after('inventory_service_status');
            $table->string('billing_account', 255)->nullable()->after('financial_status');
            $table->date('payment_due_date')->nullable()->after('billing_account');
            $table->string('payment_date', 64)->nullable()->after('payment_due_date');
            $table->string('temp_need', 255)->nullable()->after('payment_date');
            $table->string('ownership_type', 120)->nullable()->after('temp_need');

            // --- Manual operator data (never importable after initial load) --
            $table->text('notes')->nullable()->after('ownership_type');
            $table->char('row_color', 7)->nullable()->after('notes');

            // --- Provenance / attribution ------------------------------------
            $table->boolean('is_active')->default(true)->after('row_color');
            $table->string('origin', 24)->default('inventory_import')->after('is_active');
            $table->string('source_reference', 64)->nullable()->after('origin');
            $table->foreignId('created_by_user_id')->nullable()->after('source_reference')
                ->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by_user_id')->nullable()->after('created_by_user_id')
                ->constrained('users')->nullOnDelete();

            $table->index('availability_status');
            $table->index('inventory_service_status');
            $table->index('financial_status');
            $table->index('payment_due_date');
            $table->index('is_active');
            $table->index('origin');
            $table->index(['entity_id', 'distribution_place_id'], 'starlink_accounts_entity_place_idx');
            $table->index(['classification_id', 'entity_id'], 'starlink_accounts_class_entity_idx');
            $table->index('pending_entity_hash');
            $table->index('pending_distribution_place_hash');
        });

        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE starlink_accounts ADD CONSTRAINT starlink_accounts_availability_chk CHECK (availability_status IN ('available', 'unavailable'))");
            DB::statement('ALTER TABLE starlink_accounts ADD CONSTRAINT starlink_accounts_pending_entity_pair_chk CHECK ((pending_entity_name IS NULL AND pending_entity_hash IS NULL) OR (pending_entity_name IS NOT NULL AND pending_entity_hash IS NOT NULL))');
            DB::statement('ALTER TABLE starlink_accounts ADD CONSTRAINT starlink_accounts_pending_place_pair_chk CHECK ((pending_distribution_place_name IS NULL AND pending_distribution_place_hash IS NULL) OR (pending_distribution_place_name IS NOT NULL AND pending_distribution_place_hash IS NOT NULL))');
            DB::statement("ALTER TABLE starlink_accounts ADD CONSTRAINT starlink_accounts_row_color_chk CHECK (row_color IS NULL OR row_color REGEXP '^#[0-9A-Fa-f]{6}$')");
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'mysql') {
            foreach ([
                'starlink_accounts_row_color_chk',
                'starlink_accounts_pending_place_pair_chk',
                'starlink_accounts_pending_entity_pair_chk',
                'starlink_accounts_availability_chk',
            ] as $constraint) {
                DB::statement("ALTER TABLE starlink_accounts DROP CHECK {$constraint}");
            }
        }

        // Foreign keys first: MySQL may back them with the composite indexes
        // dropped below.
        Schema::table('starlink_accounts', function (Blueprint $table): void {
            $table->dropForeign(['classification_id']);
            $table->dropForeign(['entity_id']);
            $table->dropForeign(['distribution_place_id']);
            $table->dropForeign(['created_by_user_id']);
            $table->dropForeign(['updated_by_user_id']);
        });

        Schema::table('starlink_accounts', function (Blueprint $table): void {
            $table->dropIndex('starlink_accounts_entity_place_idx');
            $table->dropIndex('starlink_accounts_class_entity_idx');
            $table->dropIndex(['availability_status']);
            $table->dropIndex(['inventory_service_status']);
            $table->dropIndex(['financial_status']);
            $table->dropIndex(['payment_due_date']);
            $table->dropIndex(['is_active']);
            $table->dropIndex(['origin']);
            $table->dropIndex(['pending_entity_hash']);
            $table->dropIndex(['pending_distribution_place_hash']);
        });

        Schema::table('starlink_accounts', function (Blueprint $table): void {
            $table->dropColumn([
                'classification_id', 'entity_id', 'distribution_place_id',
                'pending_entity_name', 'pending_entity_hash',
                'pending_distribution_place_name', 'pending_distribution_place_hash',
                'availability_status', 'inventory_service_status',
                'financial_status', 'billing_account', 'payment_due_date', 'payment_date',
                'temp_need', 'ownership_type', 'notes', 'row_color',
                'is_active', 'origin', 'source_reference',
                'created_by_user_id', 'updated_by_user_id',
            ]);
        });
    }
};
