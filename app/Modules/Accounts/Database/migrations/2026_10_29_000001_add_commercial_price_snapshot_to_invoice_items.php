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
        Schema::table('provider_billing_invoice_batch_items', function (Blueprint $table): void {
            $table->foreignId('commercial_plan_price_id')->nullable()->after('customer_due_usd')
                ->constrained('commercial_plan_prices', 'id', 'pbibi_commercial_price_fk')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        // Which price version an issued invoice row was billed at is its
        // evidence: never dropped to fit the older schema.
        if (DB::table('provider_billing_invoice_batch_items')->whereNotNull('commercial_plan_price_id')->exists()) {
            throw new RuntimeException('Invoice rows carry commercial prices; retain this additive schema during rollback.');
        }
        Schema::table('provider_billing_invoice_batch_items', function (Blueprint $table): void {
            // By the name up() gave it: the default name this used to drop
            // does not exist on MySQL, so the rollback could never run there.
            if (DB::getDriverName() === 'sqlite') {
                $table->dropForeign(['commercial_plan_price_id']);
            } else {
                $table->dropForeign('pbibi_commercial_price_fk');
            }
            $table->dropColumn('commercial_plan_price_id');
        });
    }
};
