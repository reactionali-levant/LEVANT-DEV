<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The machine key behind a failure reason.
 *
 * `failure_reason` keeps carrying the human sentence; this column carries the
 * catalog code (`ActivationFailureReason`) so failures can be counted without
 * parsing Arabic. Nullable and unconstrained on purpose: historic failures
 * predate the catalog and stay NULL, and adding a reason to the catalog must
 * not need a schema change — the enum is the validator, not a CHECK.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('intake_activation_jobs', function (Blueprint $table): void {
            $table->string('failure_reason_code', 32)->nullable()->after('failure_reason');
        });
    }

    public function down(): void
    {
        Schema::table('intake_activation_jobs', function (Blueprint $table): void {
            $table->dropColumn('failure_reason_code');
        });
    }
};
