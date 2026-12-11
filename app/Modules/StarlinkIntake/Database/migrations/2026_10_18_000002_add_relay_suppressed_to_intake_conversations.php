<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * May this request draft be mirrored into its requester's support relay?
 *
 * A holder of `starlink-intake.requests.submit-anywhere` builds a request for
 * any Classification in their private chat, and the relay copies that chat
 * into the support group of their OWN Classification — so Classification A's
 * group would watch a request for Classification B being built: its branch
 * codes and names, its device numbers, its reasons. A draft started while
 * the requester holds the permission is therefore kept out of the relay for
 * as long as it exists (owner ruling, 2026-10-18; `IntakeRelayPolicy`).
 *
 * A column, not the permission read again on every message: the permission
 * can be revoked while such a draft is open, and authorization must notice at
 * once — it does, `RequestDestinationService` reads the grant live — but the
 * privacy of what was already shown must not lapse with it. The answers typed
 * after a revocation belong to the same widened draft.
 *
 * It is a presentation marker and authorizes nothing. Its own column rather
 * than a key in `collected`, which is the requester's answers and becomes the
 * request.
 *
 * Default false, and no backfill: a conversation open at deploy time keeps
 * the relay behaviour it started with, and nothing guesses which historical
 * drafts were filed under the permission.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('intake_conversations', function (Blueprint $table): void {
            $table->boolean('relay_suppressed')->default(false)->after('state_version');
        });
    }

    public function down(): void
    {
        // Safe: an open draft that was held would mirror again from its next
        // message, which is exactly the behaviour before this column existed.
        Schema::table('intake_conversations', function (Blueprint $table): void {
            $table->dropColumn('relay_suppressed');
        });
    }
};
