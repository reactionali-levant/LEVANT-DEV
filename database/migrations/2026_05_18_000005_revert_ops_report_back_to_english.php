<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Undo the Arabic rename of the ops-report row from migration
 * 2026_05_18_000004. Reverts to the original English key + ASCII
 * download_path because the SSH terminal paste mangled the Arabic
 * key on deploy and added operator friction with no real benefit.
 *
 * Nothing about the catalog row's display fields changes — employees
 * still see "اكستنشن التقارير" on the Hub. Only the internal `key`
 * column and the ZIP filename revert.
 */
return new class extends Migration {
    public function up(): void
    {
        DB::table('browser_extensions')
            ->where('key', 'ليفانت-تقارير')
            ->update([
                'key'           => 'levant-ops-report',
                'download_path' => 'extensions/levant-ops-report.zip',
                'updated_at'    => now(),
            ]);
    }

    public function down(): void
    {
        DB::table('browser_extensions')
            ->where('key', 'levant-ops-report')
            ->update([
                'key'           => 'ليفانت-تقارير',
                'download_path' => 'extensions/levant-reports.zip',
                'updated_at'    => now(),
            ]);
    }
};
