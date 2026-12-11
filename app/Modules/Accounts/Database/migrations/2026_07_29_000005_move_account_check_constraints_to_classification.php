<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Moves the two `starlink_accounts` CHECK constraints onto the classification.
 *
 * Both were written when the intake party owned the allocation bucket:
 *
 *   starlink_accounts_available_ready_chk
 *       an account may only be `available` if it has a device type, a party and
 *       an allocation order
 *   starlink_accounts_pending_classification_party_chk
 *       an account awaiting a classification decision may not already be filed
 *       under a party
 *
 * Once the writers stopped filling `intake_party_id`, the first one blocked
 * every legitimate write — a freshly imported account could not be marked
 * available at all — and the second stopped protecting anything, because the
 * column it guards is now always null. Both checks are recreated against
 * `classification_id`, which is what the allocator actually reads.
 *
 * MySQL only, matching the migrations that created them: SQLite cannot add a
 * constraint to an existing table, and the suite's invariant tests that care
 * about these rules are the MySQL ones.
 */
return new class extends Migration
{
    private const AVAILABLE_READY = 'starlink_accounts_available_ready_chk';

    private const PENDING_PARTY = 'starlink_accounts_pending_classification_party_chk';

    private const PENDING_CLASSIFICATION = 'starlink_accounts_pending_classification_owner_chk';

    public function up(): void
    {
        if (DB::getDriverName() !== 'mysql' || ! Schema::hasTable('starlink_accounts')) {
            return;
        }

        // An available row with no classification would make the new constraint
        // unsatisfiable. Name the count rather than letting ALTER TABLE fail
        // halfway through a deployment.
        $unowned = DB::table('starlink_accounts')
            ->where('allocation_status', 'available')
            ->whereNull('classification_id')
            ->count();

        if ($unowned > 0) {
            throw new RuntimeException(sprintf(
                'cannot move %s onto classification_id: %d available account(s) have no classification. '
                .'Run classifications:verify-intake-consolidation first.',
                self::AVAILABLE_READY,
                $unowned,
            ));
        }

        $conflicting = DB::table('starlink_accounts')
            ->whereNotNull('pending_classification_hash')
            ->whereNotNull('classification_id')
            ->count();

        if ($conflicting > 0) {
            throw new RuntimeException(sprintf(
                'cannot add %s: %d account(s) are both awaiting a classification decision and already '
                .'filed under one.',
                self::PENDING_CLASSIFICATION,
                $conflicting,
            ));
        }

        $this->dropCheck(self::AVAILABLE_READY);
        DB::statement(
            'ALTER TABLE starlink_accounts ADD CONSTRAINT '.self::AVAILABLE_READY
            ." CHECK (allocation_status <> 'available' OR (device_type IS NOT NULL "
            .'AND classification_id IS NOT NULL AND allocation_order IS NOT NULL))'
        );

        $this->dropCheck(self::PENDING_PARTY);
        $this->dropCheck(self::PENDING_CLASSIFICATION);
        DB::statement(
            'ALTER TABLE starlink_accounts ADD CONSTRAINT '.self::PENDING_CLASSIFICATION
            .' CHECK (pending_classification_hash IS NULL OR classification_id IS NULL)'
        );
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'mysql' || ! Schema::hasTable('starlink_accounts')) {
            return;
        }

        // Reverting re-imposes the party requirement, which rows written by the
        // classification-owned code path cannot satisfy. Refuse rather than
        // leave the table in a state where the constraint exists but is violated.
        $partyless = DB::table('starlink_accounts')
            ->where('allocation_status', 'available')
            ->whereNull('intake_party_id')
            ->count();

        if ($partyless > 0) {
            throw new RuntimeException(sprintf(
                'cannot restore the party-based %s: %d available account(s) have no intake_party_id.',
                self::AVAILABLE_READY,
                $partyless,
            ));
        }

        $this->dropCheck(self::PENDING_CLASSIFICATION);
        $this->dropCheck(self::PENDING_PARTY);
        DB::statement(
            'ALTER TABLE starlink_accounts ADD CONSTRAINT '.self::PENDING_PARTY
            .' CHECK (pending_classification_hash IS NULL OR intake_party_id IS NULL)'
        );

        $this->dropCheck(self::AVAILABLE_READY);
        DB::statement(
            'ALTER TABLE starlink_accounts ADD CONSTRAINT '.self::AVAILABLE_READY
            ." CHECK (allocation_status <> 'available' OR (device_type IS NOT NULL "
            .'AND intake_party_id IS NOT NULL AND allocation_order IS NOT NULL))'
        );
    }

    /** Drops a CHECK if present. Absent is fine — a fresh database never had it. */
    private function dropCheck(string $name): void
    {
        $exists = DB::table('information_schema.table_constraints')
            ->where('table_schema', DB::getDatabaseName())
            ->where('table_name', 'starlink_accounts')
            ->where('constraint_name', $name)
            ->exists();

        if ($exists) {
            DB::statement('ALTER TABLE starlink_accounts DROP CHECK '.$name);
        }
    }
};
