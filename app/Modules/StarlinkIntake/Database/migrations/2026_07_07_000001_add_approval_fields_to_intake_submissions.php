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
            $table->string('approval_status', 24)->default('not_required')->after('status')->index();
            $table->timestamp('approval_requested_at')->nullable()->after('approval_status');
            $table->timestamp('approved_at')->nullable()->after('approval_requested_at');
            $table->foreignId('approved_by_operator_id')->nullable()->after('approved_at')->constrained('intake_operators')->nullOnDelete();
            $table->timestamp('rejected_at')->nullable()->after('approved_by_operator_id');
            $table->foreignId('rejected_by_operator_id')->nullable()->after('rejected_at')->constrained('intake_operators')->nullOnDelete();
            $table->text('rejection_reason')->nullable()->after('rejected_by_operator_id');

            $table->index(['command', 'approval_status'], 'intake_submissions_command_approval_idx');
        });
    }

    public function down(): void
    {
        Schema::table('intake_submissions', function (Blueprint $table): void {
            $table->dropIndex('intake_submissions_command_approval_idx');
            $table->dropConstrainedForeignId('rejected_by_operator_id');
            $table->dropConstrainedForeignId('approved_by_operator_id');
            $table->dropColumn([
                'approval_status',
                'approval_requested_at',
                'approved_at',
                'rejected_at',
                'rejection_reason',
            ]);
        });
    }
};
