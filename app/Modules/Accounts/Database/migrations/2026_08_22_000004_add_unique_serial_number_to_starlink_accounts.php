<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * One serial, one account — the Activation V2 production-readiness invariant.
 *
 * The active-job uniques hold Activation-vs-Activation races, but Smart
 * Import never touches activation jobs: while a Case C job carried its
 * unwritten serial, an import could stamp the same serial onto a different
 * account and the success write would mint a twin. This index is the
 * structural answer, and `ActivationWorkflowGate` refuses to run V2 while it
 * is absent — enabling V2 before the data-cleanup phase is impossible, not
 * merely inadvisable.
 *
 * Three steps, in one migration, deliberately:
 *
 *  1. empty-string serials become NULL — '' is a value to a unique index and
 *     two of them would collide, while NULLs stay distinct on every engine;
 *  2. stored serials are normalised to the lookup form (UPPER/TRIM) every V2
 *     writer already produces, so raw and normalised are one form;
 *  3. duplicates are counted AFTER that normalisation and the migration
 *     refuses with the offending serials named — a deploy against a dirty
 *     estate must fail at the census, loudly, before the index half-lands.
 *
 * The refusal is the pre-deploy gate the Activation V2 rollout demanded:
 * production runs the serial census, fixes duplicates by hand, and only then
 * does this migration — and with it V2 — go live.
 */
return new class extends Migration
{
    private const INDEX = 'starlink_accounts_serial_number_unique';

    public function up(): void
    {
        DB::table('starlink_accounts')
            ->whereNotNull('serial_number')
            ->whereRaw("TRIM(serial_number) = ''")
            ->update(['serial_number' => null]);

        DB::table('starlink_accounts')
            ->whereNotNull('serial_number')
            ->update(['serial_number' => DB::raw('UPPER(TRIM(serial_number))')]);

        $duplicates = DB::table('starlink_accounts')
            ->select('serial_number')
            ->whereNotNull('serial_number')
            ->groupBy('serial_number')
            ->havingRaw('COUNT(*) > 1')
            ->pluck('serial_number');

        if ($duplicates->isNotEmpty()) {
            throw new RuntimeException(
                'Cannot add '.self::INDEX.': duplicated serial(s) after normalisation: '
                .$duplicates->implode(', ').'. Resolve them first — one physical device, one account.'
            );
        }

        Schema::table('starlink_accounts', function (Blueprint $table): void {
            $table->unique('serial_number', self::INDEX);
        });
    }

    public function down(): void
    {
        // The normalisation is not reversed — the original spellings are gone
        // and inventing them back would be fabrication. Dropping the index is
        // enough to return to pre-V2 behaviour.
        Schema::table('starlink_accounts', function (Blueprint $table): void {
            $table->dropUnique(self::INDEX);
        });
    }
};
