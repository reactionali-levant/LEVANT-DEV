<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A deleted user is a tombstone, not a missing row.
 *
 * Around fifty columns reference `users`: who filed a request, who decided it,
 * who imported a workbook, who answered a supplier question. Removing the row
 * either failed on a RESTRICT key, erased the attribution through a
 * `nullOnDelete`, or took the history with it through a cascade — so deletion
 * was refused for anybody who had ever done anything. Keeping the row keeps
 * every reference exactly as it was; `UserDeletionService` strips what made it
 * a person who can sign in (address, password, chat, tokens, sessions, 2FA,
 * permissions and grants) and stamps this column.
 *
 * Nullable and empty for every existing row: nobody is deleted by deploying.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->timestamp('deleted_at')->nullable()->index()->after('disabled_at');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropIndex(['deleted_at']);
            $table->dropColumn('deleted_at');
        });
    }
};
