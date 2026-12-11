<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `temp_need` becomes `ameen_code` — رمز الأمين.
 *
 * ## Why a rename and not a new column
 *
 * `temp_need` (مؤقت للحاجة) arrived with the Levant Link parity block as a
 * free-text placeholder the business kept for a future need. It never acquired
 * one: an audit of every reference at 1c9aa54 found list membership only —
 * the financial category, the sensitive-field list, the export's sensitive
 * columns, the CSV alias table, `AccountRowDiff::IMPORTABLE`, the lookup bot's
 * NEVER_SENT list — and not one line anywhere reads its VALUE to decide
 * anything. It is exactly the placeholder it was described as.
 *
 * That future need has now arrived and it is Finance's: the code their external
 * accounting program (الأمين) uses for the account. So the column is renamed
 * rather than dropped-and-recreated, because a rename carries whatever an
 * operator has already typed into it across unchanged, and because two columns
 * — one dead, one live — is the outcome nobody wants.
 *
 * ## Still a string, deliberately
 *
 * The values usually look numeric and are NOT numbers. `00012345` is not
 * `12345`, and an identifier longer than fifteen digits does not survive a
 * float. The column keeps its `string(255)` shape: 255 is the platform's
 * ordinary text-column boundary, inherited, not a business rule about Ameen
 * codes. There is no uniqueness, no grammar and no generation — Finance says
 * what the code is.
 *
 * ## No data is touched
 *
 * A rename preserves every stored value and every NULL. `down()` reverses it
 * exactly, so a rollback restores the old name with the same contents.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('starlink_accounts', 'temp_need')) {
            return;
        }

        Schema::table('starlink_accounts', function (Blueprint $table): void {
            $table->renameColumn('temp_need', 'ameen_code');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('starlink_accounts', 'ameen_code')) {
            return;
        }

        Schema::table('starlink_accounts', function (Blueprint $table): void {
            $table->renameColumn('ameen_code', 'temp_need');
        });
    }
};
