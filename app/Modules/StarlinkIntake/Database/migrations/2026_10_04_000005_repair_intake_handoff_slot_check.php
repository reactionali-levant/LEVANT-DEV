<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * `intake_handoff_slot_chk`, as it was meant.
 *
 * The handoff migration (2026_09_30_000001) declared
 *
 *     (status = 'active' AND active_slot = 1) OR (status <> 'active' AND active_slot IS NULL)
 *
 * and MySQL lets a row through a CHECK whose expression is NULL, not only
 * TRUE. An `active` handoff with no slot makes the first half NULL (`NULL = 1`)
 * and the second FALSE, so `NULL OR FALSE` is NULL — accepted. Such a row is a
 * handoff that says it is waiting while holding no slot: invisible to
 * `UNIQUE (submission_id, active_slot)`, to `hasActiveSupplierHandoff()` and so
 * to `isOperatorActionable()`, while its card's buttons still decide it.
 *
 * Repaired forward, never by editing the migration that already ran: the
 * constraint is dropped and re-added with the NULL spelled out. If a row
 * already breaks the corrected rule, this refuses to run and names it — what
 * it should become is a decision about a real request, not a migration's.
 *
 * MySQL only, as the original CHECK is; SQLite never had one.
 */
return new class extends Migration
{
    private const CORRECTED = "(status = 'active' AND active_slot IS NOT NULL AND active_slot = 1) OR (status <> 'active' AND active_slot IS NULL)";

    private const ORIGINAL = "(status = 'active' AND active_slot = 1) OR (status <> 'active' AND active_slot IS NULL)";

    public function up(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return;
        }

        $offending = DB::table('intake_supplier_handoffs')
            ->where(fn ($q) => $q->where('status', 'active')->where(fn ($slot) => $slot->whereNull('active_slot')->orWhere('active_slot', '<>', 1)))
            ->orWhere(fn ($q) => $q->where('status', '<>', 'active')->whereNotNull('active_slot'))
            ->pluck('id')
            ->all();
        if ($offending !== []) {
            throw new RuntimeException(
                'intake_supplier_handoffs rows break the corrected slot rule (ids: '.implode(', ', $offending).'). '
                .'Decide each handoff — active with its slot, or ended without one — then run this again.'
            );
        }

        DB::statement('ALTER TABLE intake_supplier_handoffs DROP CHECK intake_handoff_slot_chk');
        DB::statement('ALTER TABLE intake_supplier_handoffs ADD CONSTRAINT intake_handoff_slot_chk CHECK ('.self::CORRECTED.')');
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return;
        }

        DB::statement('ALTER TABLE intake_supplier_handoffs DROP CHECK intake_handoff_slot_chk');
        DB::statement('ALTER TABLE intake_supplier_handoffs ADD CONSTRAINT intake_handoff_slot_chk CHECK ('.self::ORIGINAL.')');
    }
};
