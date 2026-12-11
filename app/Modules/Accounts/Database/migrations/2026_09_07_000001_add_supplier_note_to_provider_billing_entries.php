<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What the supplier wanted to say about one payment.
 *
 * A rare package, an unusual arrangement, a clarification the number alone does
 * not carry. Finance reads it while reconciling; it is context, never money.
 *
 * ## Additive, on a table that is already in production
 *
 * A new nullable column rather than an edit to
 * `2026_09_06_000001_create_provider_billing_tables`, which has run. Every row
 * captured before today keeps `NULL`, and every read path treats that as "no
 * note" rather than as missing data.
 *
 * ## Not a correction mechanism
 *
 * The note is part of the historical capture and is never edited afterwards.
 * Restating a payment is what the append-only correction is for — a superseding
 * row with an actor, both amounts and a reason. Letting the supplier quietly
 * rewrite the sentence attached to a committed number would give them exactly
 * the ability the correction flow exists to keep out of their hands.
 *
 * ## 1000 characters
 *
 * Long enough for a real explanation, short enough that the column is a
 * sentence rather than a document — and bounded because it reaches a
 * spreadsheet cell, a table cell and an audit trail.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('provider_billing_entries', function (Blueprint $table): void {
            $table->string('supplier_note', 1000)->nullable()->after('provider_paid_at');
        });
    }

    public function down(): void
    {
        Schema::table('provider_billing_entries', function (Blueprint $table): void {
            $table->dropColumn('supplier_note');
        });
    }
};
