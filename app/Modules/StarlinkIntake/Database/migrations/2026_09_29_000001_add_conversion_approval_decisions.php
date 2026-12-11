<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Every Operator conversion is now a decision the Classification Supervisor
 * approves (owner decision, 2026-09-29) — the conversion ITSELF, whatever the
 * target type's own approval policy. Until this, a conversion to a fault took
 * effect at once and a conversion to a gated type rode on the target's
 * ordinary approval; a rejection of that approval closed the whole request.
 *
 * Now a rejected conversion leaves the request as it was before the Operator
 * proposed it: its previous type, payload and approval, pending, back with the
 * Operators. Restoring the approval needs what the conversion used to discard.
 *
 * ## `intake_submission_conversions.from_approval`
 *
 * The approval the request held BEFORE the proposal — who approved it and
 * when — written once, with the rest of the row. `previous_approval_status`
 * already kept the status; the attribution was nulled and lost, so a restore
 * could not have put back who had approved the original. NULL on every row
 * written before this: those conversions are never restored.
 *
 * ## `intake_submission_conversions.requires_approval`
 *
 * True for every conversion from now on; false for the history, which took
 * effect under the earlier rule. It records which rule the row was made under,
 * so «approved», «rejected» and «applied at once» stay distinguishable.
 *
 * ## `intake_submission_conversion_decisions`
 *
 * The Supervisor's decision on one conversion: approved or rejected, by whom,
 * when, optionally why, and — for a rejection — the revision the restored
 * request was given. Append-only, and `UNIQUE (conversion_id)`: a conversion
 * is decided once, so two decisions racing each other cannot both commit even
 * past the row lock. The conversion row itself stays exactly as written.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('intake_submission_conversions', function (Blueprint $table): void {
            $table->json('from_approval')->nullable()->after('new_approval_status');
            $table->boolean('requires_approval')->default(false)->after('from_approval');
        });

        Schema::create('intake_submission_conversion_decisions', function (Blueprint $table): void {
            $table->id();
            // Named explicitly: the generated names run past MySQL's 64-character
            // identifier limit on this table and the migration would not run.
            $table->foreignId('conversion_id')
                ->constrained('intake_submission_conversions', indexName: 'intake_conv_decision_conversion_fk')->cascadeOnDelete();
            $table->string('decision', 16);
            $table->foreignId('decided_by_supervisor_id')->nullable()
                ->constrained('intake_party_supervisors', indexName: 'intake_conv_decision_supervisor_fk')->nullOnDelete();
            $table->foreignId('decided_by_user_id')->nullable()
                ->constrained('users', indexName: 'intake_conv_decision_user_fk')->nullOnDelete();
            $table->text('reason')->nullable();
            $table->unsignedInteger('restored_revision')->nullable();
            $table->timestamp('created_at');

            $table->unique('conversion_id', 'intake_conversion_decision_unique');
        });

        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE intake_submission_conversion_decisions ADD CONSTRAINT intake_conversion_decision_value CHECK (decision IN ('approved','rejected'))");
            // A rejection restores the request at a new revision; an approval never does.
            DB::statement("ALTER TABLE intake_submission_conversion_decisions ADD CONSTRAINT intake_conversion_decision_restore CHECK ((decision = 'rejected') = (restored_revision IS NOT NULL))");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('intake_submission_conversion_decisions');

        Schema::table('intake_submission_conversions', function (Blueprint $table): void {
            $table->dropColumn(['from_approval', 'requires_approval']);
        });
    }
};
