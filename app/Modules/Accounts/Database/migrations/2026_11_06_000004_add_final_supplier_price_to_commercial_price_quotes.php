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
        Schema::table('commercial_price_quotes', function (Blueprint $table): void {
            // The FROZEN total supplier baseline B for this configuration,
            // computed at quote time by the same basis as `final_sell_price_minor`
            // (direct whole-configuration supplier price when present, otherwise
            // the base plan's supplier price plus each block's supplier price x
            // quantity — each amount counted once). Nullable: a quote priced
            // before a complete supplier baseline existed carries none, and the
            // invoice export refuses (never guesses) such a non-free row. A quote
            // is insert-only, so this value never changes once written.
            $table->bigInteger('final_supplier_price_minor')->nullable()->after('final_sell_price_minor');
        });
    }

    public function down(): void
    {
        if (DB::table('commercial_price_quotes')->whereNotNull('final_supplier_price_minor')->exists()) {
            throw new RuntimeException('Price quotes carry a frozen supplier baseline; retain this additive column during rollback.');
        }
        Schema::table('commercial_price_quotes', function (Blueprint $table): void {
            $table->dropColumn('final_supplier_price_minor');
        });
    }
};
