<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Stores the sender's Telegram @username (when they have one) so the operator
 * card — and any later lookup — can show who to contact, not just the label.
 * Falls back to the numeric id at render time when null.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('intake_submissions', function (Blueprint $table): void {
            $table->string('sender_username', 64)->nullable()->after('sender_label');
        });
    }

    public function down(): void
    {
        Schema::table('intake_submissions', function (Blueprint $table): void {
            $table->dropColumn('sender_username');
        });
    }
};
