<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('commercial_plan_prices', function (Blueprint $table): void {
            // «سعر المورد الأساسي» B — the plan's regular supplier price, the
            // baseline the month-end invoice formula divides A by. Nullable:
            // legacy rows have no baseline and the owner enters it; the invoice
            // export refuses (never guesses) a non-free row whose plan has none.
            // It is DISTINCT from `cost_minor` (internal cost), which keeps its
            // meaning and data untouched. Versioned and immutable like
            // `sell_price_minor`: a new baseline is a new price row, so an issued
            // invoice's snapshot never moves.
            $table->bigInteger('supplier_price_minor')->nullable()->after('sell_price_minor');
        });
    }

    public function down(): void
    {
        // An owner-entered supplier baseline is catalog data, not a default:
        // refuse to drop it while any plan carries one, so a rollback cannot
        // silently erase prices somebody keyed in.
        if (DB::table('commercial_plan_prices')->whereNotNull('supplier_price_minor')->exists()) {
            throw new RuntimeException('Commercial plan prices carry a supplier baseline; retain this additive column during rollback.');
        }
        Schema::table('commercial_plan_prices', function (Blueprint $table): void {
            $table->dropColumn('supplier_price_minor');
        });
    }
};
