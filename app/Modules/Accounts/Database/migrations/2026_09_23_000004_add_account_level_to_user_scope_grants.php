<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A scope grant may now name one exact Starlink account.
 *
 * Classification, Entity and Distribution Place grants cover everything below
 * them. Sometimes the owner wants a person to see four accounts and nothing
 * else, and the only way to say that was a grant on a whole branch. This adds
 * the fourth level to the SAME table, so `AccountScopeResolver` stays the only
 * filter and the union of levels is one `OR` inside it — not a second list
 * checked by some controllers and forgotten by others.
 *
 * `scope_key` gains `a:<id>`; the `(user_id, scope_key)` unique keeps it
 * duplicate-free. On MySQL the "exactly one level per row" CHECK is replaced by
 * the four-column version — the old one would refuse every account grant.
 * A deleted account takes its grants with it.
 */
return new class extends Migration
{
    private const OLD_CHECK = 'user_scope_grant_exactly_one_chk';

    private const NEW_CHECK = 'user_scope_grant_exactly_one_level_chk';

    public function up(): void
    {
        Schema::table('user_scope_grants', function (Blueprint $table): void {
            $table->foreignId('starlink_account_id')->nullable()->after('distribution_place_id')
                ->constrained('starlink_accounts')->cascadeOnDelete();
        });

        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE user_scope_grants DROP CHECK '.self::OLD_CHECK);
            DB::statement(
                'ALTER TABLE user_scope_grants ADD CONSTRAINT '.self::NEW_CHECK.' CHECK ('
                .'(classification_id IS NOT NULL) + (entity_id IS NOT NULL) + (distribution_place_id IS NOT NULL)'
                .' + (starlink_account_id IS NOT NULL) = 1)'
            );
        }
    }

    public function down(): void
    {
        // The three-level CHECK cannot hold while an account grant exists.
        DB::table('user_scope_grants')->whereNotNull('starlink_account_id')->delete();

        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE user_scope_grants DROP CHECK '.self::NEW_CHECK);
            DB::statement(
                'ALTER TABLE user_scope_grants ADD CONSTRAINT '.self::OLD_CHECK.' CHECK ('
                .'(classification_id IS NOT NULL) + (entity_id IS NOT NULL) + (distribution_place_id IS NOT NULL) = 1)'
            );
        }

        Schema::table('user_scope_grants', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('starlink_account_id');
        });
    }
};
