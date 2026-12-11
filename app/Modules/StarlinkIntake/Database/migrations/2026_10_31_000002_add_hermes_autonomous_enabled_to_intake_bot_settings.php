<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The master switch for Hermes's autonomous operator mode.
 *
 * OFF (the default) means Hermes acts only on what the owner directs and pulls
 * or claims no request of its own. ON means Hermes may pull approved actionable
 * requests across its scope and work them. It lives on the intake settings
 * singleton — the same place the bot's operational destinations live. It is
 * `$guarded` and read-only in Phase 1: no setter writes it yet, so today it can
 * change only through the audited admin path still to be built (OPERATIONS.md
 * § 2, pre-go-live). It is read server-side before any autonomous pull, never
 * trusted from the client.
 *
 * Nullable-safe via a false default: every estate has it off until the owner
 * turns it on. This flag does not grant authority — Hermes's operator identity
 * and token do that; it only gates whether the autonomous worker runs. The
 * read endpoints and owner-directed inspection work regardless of its value.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('intake_bot_settings', function (Blueprint $table): void {
            $table->boolean('hermes_autonomous_enabled')
                ->default(false)
                ->after('data_entry_group_topic_id');
        });
    }

    public function down(): void
    {
        // Safe: dropping it disables autonomous mode (the conservative state)
        // and changes nothing about requests already worked or recorded.
        Schema::table('intake_bot_settings', function (Blueprint $table): void {
            $table->dropColumn('hermes_autonomous_enabled');
        });
    }
};
