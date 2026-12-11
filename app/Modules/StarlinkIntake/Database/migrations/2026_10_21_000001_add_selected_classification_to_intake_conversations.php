<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The Classification an Operator chose before choosing a branch.
 *
 * An Operator who serves more than one Classification is asked which one a
 * New Activation is for before they are offered its branches (owner,
 * 2026-10-21) — they used to get every branch of every Classification in one
 * list, with nothing establishing which Classification they were filing for.
 * The choice narrows every later step: the branches offered, a typed branch
 * code, and the final check (`RequestRoutingStateMachine`).
 *
 * A column beside `selected_entity_id`, for the same reasons, and RESTRICT
 * like it. The column is a narrowing, so it must never empty itself: a null
 * here means "nothing was chosen" and offers every branch the person holds —
 * a Classification deleted under a live conversation going null would widen
 * that conversation instead of ending it. The one service that deletes
 * Classifications (`AccountEstateCleanResetService`) releases the link and
 * expires the conversation in the same step.
 *
 * It authorises nothing. Every step re-reads the person's live authority, and
 * a choice they no longer hold restarts the request.
 *
 * Null for every existing row, and no backfill: a conversation open at deploy
 * time finishes the way it started, with the branch deciding.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('intake_conversations', function (Blueprint $table): void {
            $table->foreignId('selected_classification_id')->nullable()->after('acting_user_id')
                ->constrained('classifications')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        // Rolled back with the code that reads it: a conversation still asking
        // the Classification question restarts (an unknown step), and one past
        // it continues the way the earlier release routed — every branch the
        // person holds, each re-authorised before filing.
        Schema::table('intake_conversations', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('selected_classification_id');
        });
    }
};
