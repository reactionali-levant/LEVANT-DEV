<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Whether this Classification's branches may be named in Telegram.
 *
 * The platform rule is that no hierarchy name reaches Telegram: destinations
 * are chosen by six-character public codes the server resolves, because every
 * byte of a Telegram message crosses a third party's servers and stays in a
 * chat history on a phone this company does not administer.
 *
 * This column is the owner's per-Classification exception to that rule, for
 * branches whose names are not confidential and where codes cost more in
 * mistyped requests than the names cost in exposure. It is deliberately not a
 * global switch: the decision belongs to whoever owns the branch, and two
 * Classifications may answer it differently on the same estate at the same
 * time.
 *
 * **NOT NULL, default false.** Every existing Classification keeps exactly the
 * behaviour it has today, and there is no backfill: turning this on is an act
 * somebody performs and the audit trail records, never something a deployment
 * does on their behalf.
 *
 * It is presentation only. Routing, authorisation and storage still work in
 * ids and public codes; the name is a label on a button whose callback carries
 * the code.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('classifications', function (Blueprint $table): void {
            $table->boolean('telegram_show_entity_names')
                ->default(false)
                ->after('is_active');
        });
    }

    public function down(): void
    {
        Schema::table('classifications', function (Blueprint $table): void {
            $table->dropColumn('telegram_show_entity_names');
        });
    }
};
