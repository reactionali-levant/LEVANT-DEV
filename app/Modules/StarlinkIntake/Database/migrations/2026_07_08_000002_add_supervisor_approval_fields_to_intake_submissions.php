<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('intake_submissions', function (Blueprint $table): void {
            $table->foreignId('approved_by_supervisor_id')->nullable()->after('approved_by_operator_id')->constrained('intake_party_supervisors')->nullOnDelete();
            $table->foreignId('rejected_by_supervisor_id')->nullable()->after('rejected_by_operator_id')->constrained('intake_party_supervisors')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('intake_submissions', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('rejected_by_supervisor_id');
            $table->dropConstrainedForeignId('approved_by_supervisor_id');
        });
    }
};
