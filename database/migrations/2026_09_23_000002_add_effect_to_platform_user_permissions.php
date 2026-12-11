<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A per-person permission row can now say NO.
 *
 * `platform_user_permissions` could only ever ADD a permission, so a role that
 * granted X to thirty people could not withhold X from the thirty-first
 * without a second role. `effect` makes the row tri-state:
 *
 *   no row            inherit the role
 *   effect = allow    held by this person whatever the role says
 *   effect = deny     withheld from this person whatever the role says
 *
 * Every existing row was a grant, so the default is `allow` and nothing
 * anybody holds today changes. `PlatformPermissionService::allows()` is the one
 * place the precedence is decided; every reader of this table must filter on
 * `effect`, because a deny row read as a grant is a privilege escalation.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('platform_user_permissions', function (Blueprint $table): void {
            $table->string('effect', 8)->default('allow')->after('permission_id');
        });

        DB::table('platform_user_permissions')->whereNull('effect')->update(['effect' => 'allow']);
    }

    public function down(): void
    {
        // A deny cannot be expressed by the old schema; dropping the column
        // would turn every deny into a GRANT. Remove them first.
        DB::table('platform_user_permissions')->where('effect', 'deny')->delete();

        Schema::table('platform_user_permissions', function (Blueprint $table): void {
            $table->dropColumn('effect');
        });
    }
};
