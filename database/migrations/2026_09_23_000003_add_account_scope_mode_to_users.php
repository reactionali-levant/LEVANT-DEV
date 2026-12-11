<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which accounts a person may see is now said about the PERSON, explicitly.
 *
 *   NULL          follow the role's default scope (what every user does today)
 *   'all'         every account, whatever the role's default
 *   'restricted'  exactly the union of this person's scope grants — and with
 *                 no grants, nothing
 *
 * NULL for everybody on deploy, so every current user resolves exactly as they
 * did before. Scope stays independent of the permission catalog: permissions
 * say what somebody may do, this says on which accounts.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->string('account_scope_mode', 16)->nullable()->after('role');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('account_scope_mode');
        });
    }
};
