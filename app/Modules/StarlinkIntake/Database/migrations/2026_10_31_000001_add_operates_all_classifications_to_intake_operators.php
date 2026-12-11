<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An operator that serves every classification at once.
 *
 * Human operators are assigned classification by classification through
 * `intake_operator_party`. The automated operator (Hermes) is meant to work the
 * whole estate, and enumerating every classification into the pivot — and
 * keeping it in step as classifications are added or retired — is exactly the
 * stale-child-row problem `OperatorHierarchyScopeResolver` was built to avoid.
 *
 * So this is one derived-authority flag, read by that single resolver: when set,
 * "which classifications does this operator hold" answers "all of them" live,
 * with no pivot rows to drift. Default false, so no existing operator's scope
 * changes — only an operator an administrator explicitly marks is org-wide. It
 * widens classification scope only; it is NOT admin, and it confers no
 * permission, money or history authority.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('intake_operators', function (Blueprint $table): void {
            $table->boolean('operates_all_classifications')
                ->default(false)
                ->after('is_active');
        });
    }

    public function down(): void
    {
        // Safe: scope narrows back to the pivot assignments. An org-wide
        // operator loses the estate-wide reach and keeps only whatever
        // `intake_operator_party` rows it was also given (normally none).
        Schema::table('intake_operators', function (Blueprint $table): void {
            $table->dropColumn('operates_all_classifications');
        });
    }
};
