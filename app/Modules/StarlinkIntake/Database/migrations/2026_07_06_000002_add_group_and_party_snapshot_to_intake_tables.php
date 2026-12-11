<?php

declare(strict_types=1);

use App\Modules\StarlinkIntake\Database\Support\BackfillIntakeSubmissionParties;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('intake_parties', function (Blueprint $table): void {
            $table->foreignId('group_id')->nullable()->after('operator_id')->constrained('intake_groups')->nullOnDelete();
        });

        Schema::table('intake_submissions', function (Blueprint $table): void {
            $table->foreignId('party_id')->nullable()->after('owner_operator_id')->constrained('intake_parties')->nullOnDelete();
        });

        (new BackfillIntakeSubmissionParties)();
    }

    public function down(): void
    {
        Schema::table('intake_submissions', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('party_id');
        });

        Schema::table('intake_parties', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('group_id');
        });
    }
};
