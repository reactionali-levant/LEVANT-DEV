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
        Schema::table('commercial_block_prices', function (Blueprint $table): void {
            // The supplier's regular price for ONE block of this size — the
            // per-block half of a configuration's supplier baseline B. Nullable
            // and owner-entered (never guessed); versioned/immutable like
            // `unit_sell_price_minor`.
            $table->bigInteger('unit_supplier_price_minor')->nullable()->after('unit_sell_price_minor');
        });
    }

    public function down(): void
    {
        if (DB::table('commercial_block_prices')->whereNotNull('unit_supplier_price_minor')->exists()) {
            throw new RuntimeException('Block prices carry a supplier baseline; retain this additive column during rollback.');
        }
        Schema::table('commercial_block_prices', function (Blueprint $table): void {
            $table->dropColumn('unit_supplier_price_minor');
        });
    }
};
