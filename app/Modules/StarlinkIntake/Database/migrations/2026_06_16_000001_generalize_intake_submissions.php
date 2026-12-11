<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Generalises intake_submissions so it can hold more than the /جديد shape:
 * holder_name + device_type are /جديد-specific (now nullable), and a generic
 * `payload` JSON carries per-command fields (e.g. the /أعطال problem text).
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('intake_submissions', function (Blueprint $table): void {
            $table->string('holder_name')->nullable()->change();
            $table->string('device_type', 16)->nullable()->change();
            $table->json('payload')->nullable()->after('note');
        });
    }

    public function down(): void
    {
        // Only the additive `payload` column is reverted. The nullability
        // relaxation is intentionally left in place: rows created by the
        // non-/جديد commands legitimately have NULL holder_name/device_type,
        // so re-imposing NOT NULL could fail against existing data.
        Schema::table('intake_submissions', function (Blueprint $table): void {
            $table->dropColumn('payload');
        });
    }
};
