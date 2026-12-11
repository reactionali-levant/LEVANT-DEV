<?php

declare(strict_types=1);

use App\Modules\Accounts\Services\IntakePartyConsolidationService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Data step of the consolidation: every intake party gets a canonical
 * classification, and the relations it owned are re-pointed at that
 * classification.
 *
 * The service refuses to map anything ambiguous, so this migration either
 * completes a deterministic mapping or fails loudly having written nothing.
 * Run `php artisan classifications:audit-intake-party-merge` first — it reports
 * the same conditions read-only, before the database is touched.
 *
 * Idempotent: it only fills columns that are still null, so re-running after a
 * partial failure resumes rather than duplicating.
 *
 * `down()` deliberately does NOT delete created classifications or unset the
 * links. Reversing a consolidation means deciding which of two merged histories
 * to discard, which is a business decision and not something a migration should
 * make. The supported way back is restoring the pre-hotfix database backup.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! DB::getSchemaBuilder()->hasTable('intake_parties')) {
            return;
        }
        if (DB::table('intake_parties')->count() === 0) {
            Log::info('classification.consolidation.skipped', ['reason' => 'no_intake_parties']);

            return;
        }

        $service = app(IntakePartyConsolidationService::class);

        // Throws when the mapping would be a guess. Nothing has been written at
        // this point, so the migration fails clean.
        $resolved = $service->resolveMapping();
        $touched = $service->applyMapping($resolved['mapping']);

        Log::info('classification.consolidation.applied', [
            'parties' => count($resolved['mapping']),
            'classifications_created' => $resolved['created'],
            'classifications_reused' => $resolved['reused'],
            'rows_repointed' => $touched,
        ]);
    }

    public function down(): void
    {
        Log::warning('classification.consolidation.down_is_a_noop', [
            'reason' => 'un-merging requires choosing which history to discard; restore the pre-hotfix backup instead',
        ]);
    }
};
