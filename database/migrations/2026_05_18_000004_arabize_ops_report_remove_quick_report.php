<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Two related cleanups for the Levant extensions catalog:
 *
 *   1. Rename the canonical ops-report row from English (`levant-ops-report`)
 *      to Arabic (`ليفانت-تقارير`) to match the team's preferred
 *      folder/key naming. Also point its `download_path` at the new
 *      ASCII ZIP filename (`extensions/levant-reports.zip`). Keeping
 *      the ZIP name ASCII avoids Chrome / Windows headaches at unpack
 *      time even though the source folder + recipe key are Arabic.
 *
 *   2. Delete the `levant-quick-report` row outright — the experimental
 *      "تقرير سريع" extension has been retired; its folder and recipe
 *      are gone in this same change. Nothing on the Hub should list it
 *      anymore.
 *
 * Both ops are guarded by a `where(key, ...)` clause so this migration
 * is safe to re-run after a partial failure.
 */
return new class extends Migration {
    public function up(): void
    {
        // 1. Promote the English key to Arabic + new ASCII download path.
        DB::table('browser_extensions')
            ->where('key', 'levant-ops-report')
            ->update([
                'key'           => 'ليفانت-تقارير',
                'download_path' => 'extensions/levant-reports.zip',
                'updated_at'    => now(),
            ]);

        // 2. Retire the quick-report row entirely.
        DB::table('browser_extensions')
            ->where('key', 'levant-quick-report')
            ->delete();
    }

    public function down(): void
    {
        // Reverse the rename. The quick-report row is gone for good
        // (its source files have been removed too); restoring it from
        // here would seed a broken Hub link, so we don't.
        DB::table('browser_extensions')
            ->where('key', 'ليفانت-تقارير')
            ->update([
                'key'           => 'levant-ops-report',
                'download_path' => 'extensions/levant-ops-report.zip',
                'updated_at'    => now(),
            ]);
    }
};
