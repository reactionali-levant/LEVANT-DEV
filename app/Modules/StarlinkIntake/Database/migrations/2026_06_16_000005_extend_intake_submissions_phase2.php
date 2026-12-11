<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase-2 additions to submissions:
 *  - `reference`: opaque, non-sequential public code returned to the sender so
 *    they can ask about their request via /استعلام. Nullable (legacy rows have
 *    none) but unique. NEVER the raw auto-increment id.
 *  - `owner_operator_id`: snapshot of the supervising operator at creation time,
 *    so later re-assignment of a sender's party doesn't rewrite history.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('intake_submissions', function (Blueprint $table): void {
            $table->string('reference', 24)->nullable()->unique()->after('id');
            $table->foreignId('owner_operator_id')->nullable()->after('sender_label')->constrained('intake_operators')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('intake_submissions', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('owner_operator_id');
            $table->dropColumn('reference');
        });
    }
};
