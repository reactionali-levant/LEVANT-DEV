<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * One active activation attempt per identifier, enforced structurally.
 *
 * Activation V2 deliberately keeps a previously unknown serial off the
 * account row until Billing confirms success, so the account table cannot
 * dedupe two concurrent requests carrying the same new serial — each would
 * bind a different `جاهز للتفعيل` account and the estate would end up with one
 * physical device promised twice. The job table is where both attempts must
 * meet, and `UNIQUE (identifier_value, active_slot)` is the meeting point:
 * active jobs carry `active_slot = 1`, terminal jobs carry NULL, so exactly
 * one attempt per identifier can be live while history and retries stay
 * unconstrained (MySQL and SQLite both treat NULLs as distinct here, the same
 * property the two existing active-slot uniques already rely on).
 *
 * Additive and guarded: if production already holds two live jobs sharing an
 * identifier — which the V2 resolver makes impossible going forward but old
 * data could theoretically contain — the migration refuses with the row ids
 * rather than failing halfway through an ALTER, and a person decides.
 */
return new class extends Migration
{
    private const INDEX = 'intake_activation_job_identifier_active_unique';

    public function up(): void
    {
        $duplicates = DB::table('intake_activation_jobs')
            ->select('identifier_value')
            ->where('active_slot', 1)
            ->groupBy('identifier_value')
            ->havingRaw('COUNT(*) > 1')
            ->pluck('identifier_value');

        if ($duplicates->isNotEmpty()) {
            throw new RuntimeException(
                'Cannot add '.self::INDEX.': multiple active activation jobs share identifier(s) '
                .$duplicates->implode(', ').'. Resolve them first.'
            );
        }

        Schema::table('intake_activation_jobs', function (Blueprint $table): void {
            $table->unique(['identifier_value', 'active_slot'], self::INDEX);
        });
    }

    public function down(): void
    {
        Schema::table('intake_activation_jobs', function (Blueprint $table): void {
            $table->dropUnique(self::INDEX);
        });
    }
};
