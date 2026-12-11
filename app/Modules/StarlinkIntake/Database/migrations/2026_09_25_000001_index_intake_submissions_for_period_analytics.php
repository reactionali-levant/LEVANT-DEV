<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Two indexes for the operations dashboard's two time windows.
 *
 * Every event metric asks "which requests reached this status inside the
 * period" (`status = ? AND status_updated_at BETWEEN ? AND ?`) and every
 * filing metric asks "which were filed inside it" (`created_at BETWEEN`). The
 * query plans, inspected before this was written, answered the first through
 * the single-column `status` index — which, for `done`, is most of the table
 * and grows with it — and the second with a full table scan. One dashboard
 * load runs about a dozen of each.
 *
 * `(status, status_updated_at)` turns the first into a range search, and it
 * still serves the `status = ?` lookups the old single-column index was for.
 * `created_at` serves the second. Nothing is dropped: the existing indexes stay
 * exactly as they are.
 *
 * Additive and data-free, so it runs online on InnoDB and rolls back cleanly.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('intake_submissions', function (Blueprint $table): void {
            $table->index(['status', 'status_updated_at'], 'intake_submissions_status_completed_idx');
            $table->index('created_at', 'intake_submissions_created_at_idx');
        });
    }

    public function down(): void
    {
        Schema::table('intake_submissions', function (Blueprint $table): void {
            $table->dropIndex('intake_submissions_status_completed_idx');
            $table->dropIndex('intake_submissions_created_at_idx');
        });
    }
};
