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
        Schema::table('commercial_configuration_prices', function (Blueprint $table): void {
            // The supplier's regular price for the WHOLE configuration — the
            // direct baseline that, when present, takes priority over summing
            // the base plan and its blocks (mirrors how the direct sell price
            // wins). Nullable, owner-entered, versioned/immutable like
            // `sell_price_minor`.
            $table->bigInteger('supplier_price_minor')->nullable()->after('sell_price_minor');
        });
    }

    public function down(): void
    {
        if (DB::table('commercial_configuration_prices')->whereNotNull('supplier_price_minor')->exists()) {
            throw new RuntimeException('Configuration prices carry a supplier baseline; retain this additive column during rollback.');
        }
        Schema::table('commercial_configuration_prices', function (Blueprint $table): void {
            $table->dropColumn('supplier_price_minor');
        });
    }
};
