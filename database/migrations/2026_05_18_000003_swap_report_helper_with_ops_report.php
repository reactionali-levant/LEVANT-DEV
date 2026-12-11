<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Swap the visible "اكستنشن التقارير" row on the Hub from the old
 * levant-report-helper to the new levant-ops-report.
 *
 * The new extension is a full functional replacement: same 4-button
 * menu, same "do everything + send" action, but with the trimmed
 * quick-report message format and the email line. We don't delete
 * either source dir or either catalog row — we just:
 *
 *   1. Hide levant-report-helper (status = disabled) so the Hub stops
 *      listing it.
 *   2. Take over its visible name + sort position with the new
 *      levant-ops-report row.
 *
 * Employees see a single "اكستنشن التقارير" card on the Hub; that
 * download now serves the new ZIP. They uninstall the previous local
 * sideload and load the new one in its place.
 *
 * Reversible via down(): restores the old row's name/sort and flips
 * statuses back.
 */
return new class extends Migration {
    public function up(): void
    {
        // Hide the old one — keeps the row + ZIP on disk so we can roll
        // back instantly if anything breaks.
        DB::table('browser_extensions')
            ->where('key', 'levant-report-helper')
            ->update([
                'status'     => 'disabled',
                'updated_at' => now(),
            ]);

        // Promote the new one into the slot the old row occupied:
        // same display name, same sort_order, so the Hub UI looks
        // unchanged to employees.
        DB::table('browser_extensions')
            ->where('key', 'levant-ops-report')
            ->update([
                'name'       => 'اكستنشن التقارير',
                'sort_order' => 20,
                'status'     => 'active',
                'updated_at' => now(),
            ]);
    }

    public function down(): void
    {
        DB::table('browser_extensions')
            ->where('key', 'levant-ops-report')
            ->update([
                'name'       => 'تقرير العمليات',
                'sort_order' => 40,
                'updated_at' => now(),
            ]);

        DB::table('browser_extensions')
            ->where('key', 'levant-report-helper')
            ->update([
                'status'     => 'active',
                'updated_at' => now(),
            ]);
    }
};
