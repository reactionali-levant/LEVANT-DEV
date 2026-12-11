<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Binds a sender to its party (جهة). Nullable: a sender may be unassigned until
 * an admin places it under a party. The party's operator owns the sender's
 * submissions.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('intake_senders', function (Blueprint $table): void {
            $table->foreignId('party_id')->nullable()->after('label')->constrained('intake_parties')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('intake_senders', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('party_id');
        });
    }
};
